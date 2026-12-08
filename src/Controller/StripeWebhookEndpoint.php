<?php

namespace App\Controller;

use App\Entity\PaymentMapping;
use App\Entity\StripePayout;
use App\Exception\WebhookProcessingException;
use App\Message\AccountUpdateMessage;
use App\Repository\AccountMappingRepository;
use App\Repository\PaymentMappingRepository;
use App\Repository\StripePayoutRepository;
use App\Service\ErrorContext;
use App\Service\StripeClient;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Stripe\Event;
use Stripe\Exception\InvalidRequestException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class StripeWebhookEndpoint extends AbstractController implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const HANDLED_EVENT_TYPES = [
        'account.updated',
        'charge.succeeded',
        'charge.updated',
        'charge.refunded',
        'payout.failed',
        'charge.captured'
    ];

    public const DEPRECATED_EVENT_TYPES = [
        'payment_intent.created',
        'payment_intent.succeeded',
        'payment_intent.amount_capturable_updated',
    ];

    /**
     * @var MessageBusInterface
     */
    private $bus;

    /**
     * @var StripeClient
     */
    private $stripeClient;

    /**
     * @var AccountMappingRepository
     */
    private $accountMappingRepository;

    /**
     * @var PaymentMappingRepository
     */
    private $paymentMappingRepository;

    /**
     * @var StripePayoutRepository
     */
    private $stripePayoutRepository;

    /**
     * @var string
     */
    private $webhookSellerSecret;

    /**
     * @var string
     */
    private $webhookOperatorSecret;

    /**
     * @var string
     */
    private $metadataCommercialOrderId;

    public function __construct(
        MessageBusInterface $bus,
        StripeClient $stripeClient,
        AccountMappingRepository $accountMappingRepository,
        PaymentMappingRepository $paymentMappingRepository,
        StripePayoutRepository $stripePayoutRepository,
        string $webhookSellerSecret,
        string $webhookOperatorSecret,
        string $metadataCommercialOrderId
    ) {
        $this->bus = $bus;
        $this->stripeClient = $stripeClient;
        $this->accountMappingRepository = $accountMappingRepository;
        $this->paymentMappingRepository = $paymentMappingRepository;
        $this->stripePayoutRepository = $stripePayoutRepository;
        $this->webhookSellerSecret = $webhookSellerSecret;
        $this->webhookOperatorSecret = $webhookOperatorSecret;
        $this->metadataCommercialOrderId = $metadataCommercialOrderId;
    }

    #[Route('/api/public/webhook', methods: ['POST'], name: 'handle_stripe_webhook')]
    #[OA\Post(
        summary: 'Handle Stripe webhook (deprecated)',
        description: 'Should only be called by Stripe Webhooks.',
        deprecated: true,
        responses: [
            new OA\Response(response: 200, description: 'Webhook ok'),
            new OA\Response(response: 400, description: 'Bad request'),
        ],
        tags: ['Webhook']
    )]
    public function handleStripeWebhookDeprecated(Request $request): Response
    {
        return $this->handleStripeSellerWebhook($request);
    }

    #[Route('/api/public/webhook/sellers', methods: ['POST'], name: 'handle_stripe_seller_webhook')]
    #[OA\Post(
        summary: 'Handle Stripe webhook for sellers',
        description: 'Should only be called by Stripe Webhooks (with seller secret).',
        responses: [
            new OA\Response(response: 200, description: 'Webhook ok'),
            new OA\Response(response: 400, description: 'Bad request'),
        ],
        tags: ['Sellers Webhook']
    )]
    public function handleStripeSellerWebhook(Request $request): Response
    {
        $signatureHeader = $request->headers->get('stripe-signature') ?? '';
        $payload = $request->getContent();
        if ($payload) {
            $payload = $request->getContent();
        } else {
            $payload = '';
        }

        return $this->handleStripeWebhook($payload, $signatureHeader, $this->webhookSellerSecret);
    }

    #[Route('/api/public/webhook/operator', methods: ['POST'], name: 'handle_stripe_operator_webhook')]
    #[OA\Post(
        summary: 'Handle Stripe webhook for operator',
        description: 'Should only be called by Stripe Webhooks (with operator secret).',
        responses: [
            new OA\Response(response: 200, description: 'Webhook ok'),
            new OA\Response(response: 400, description: 'Bad request'),
        ],
        tags: ['Operator Webhook']
    )]
    public function handleStripeOperatorWebhook(Request $request): Response
    {
        $signatureHeader = $request->headers->get('stripe-signature') ?? '';
        $payload = $request->getContent();
        if ($payload) {
            $payload = $request->getContent();
        } else {
            $payload = '';
        }

        return $this->handleStripeWebhook($payload, $signatureHeader, $this->webhookOperatorSecret);
    }

    protected function handleStripeWebhook(string $payload, string $signatureHeader, string $webhookSecret): Response
    {
        try {
            $eventType = '';
            $event = $this->stripeClient->webhookConstructEvent($payload, $signatureHeader, $webhookSecret);
            if (isset($event['type'])) {
                $eventType = $event['type'];
                if (!is_array($eventType)) {
                    $eventType = (array) $eventType;
                }
                $eventType = implode('', $eventType);
            }
        } catch (\UnexpectedValueException $e) {
            $this->logger->error('Invalid payload.');

            return new Response('Invalid payload.', Response::HTTP_BAD_REQUEST);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            $this->logger->error('Invalid signature.');

            return new Response('Invalid signature.', Response::HTTP_BAD_REQUEST);
        }

        if (in_array($event['type'], self::DEPRECATED_EVENT_TYPES)) {
            return new Response(sprintf(
                'The event type %s is no longer required and can be removed in the webhook settings.',
                $eventType
            ), Response::HTTP_OK);
        }

        if (!in_array($event['type'], self::HANDLED_EVENT_TYPES)) {
            $this->logger->error(sprintf('Unhandled event type %s.', (string) $event['type']));

            return new Response('Unhandled event type', Response::HTTP_BAD_REQUEST);
        }

        $message = '';
        $status = Response::HTTP_OK;
        try {
            switch ($event->type) {
                case 'account.updated':
                    $message = $this->handleAccountEvent($event);
                    break;
                case 'charge.succeeded':
                case 'charge.updated':
                case 'charge.captured':
                case 'charge.refunded':
                    $message = $this->handleChargeEvent($event);
                    break;
                case 'payout.failed':
                    $message = $this->handlePayoutFailedEvent($event);
                    break;
            }
        } catch (WebhookProcessingException $e) {
            // Intentional failure: the message is controlled by this application and safe to return.
            $message = $e->getMessage();
            $status = $e->getHttpStatus();
        } catch (\Throwable $e) {
            // Never return upstream (Stripe, database, ...) error messages to the caller.
            $this->logger->error('Could not process Stripe webhook event.', [
                'eventType' => $eventType,
            ] + ErrorContext::fromThrowable($e));
            $message = 'Webhook processing failed.';
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
        }

        return new Response($message, $status);
    }

    /**
     * @throws \Exception
     */
    private function handleAccountEvent(Event $event): string
    {
        $stripeAccount = $event->data->object;

        $accountMapping = $this->accountMappingRepository->findOneByStripeAccountId($stripeAccount['id']);
        if (null === $accountMapping) {
            $this->logger->info(sprintf('Ignoring account.updated event for non-Mirakl Stripe account: %s', $stripeAccount['id']));

            return 'Ignoring account.updated event for non-Mirakl Stripe account.';
        }

        if (!$stripeAccount['details_submitted']) {
            $this->logger->info(sprintf('Ignoring account.updated event until details are submitted for account: %s', $stripeAccount['id']));

            return 'Ignoring account.updated event until details are submitted for account.';
        }

        $accountMapping->setOnboardingToken(null);
        $accountMapping->setOnboardingTokenExpiresAt(null);
        $accountMapping->setPayoutEnabled($stripeAccount['payouts_enabled']);
        $accountMapping->setPayinEnabled($stripeAccount['charges_enabled']);
        $accountMapping->setDisabledReason($stripeAccount['requirements']['disabled_reason']);

        $this->accountMappingRepository->flush();

        $this->bus->dispatch(new AccountUpdateMessage($accountMapping->getMiraklShopId(), $stripeAccount['id']));

        return 'Account mapping updated.';
    }

    /**
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    private function handleChargeEvent(Event $event): string
    {
        $charge = $event->data->object;
        assert($charge instanceof \Stripe\Charge);

        if (!empty($event->account)) {
            // Source: https://docs.stripe.com/use-stripe-apps/mirakl/payments
            // When implementing payments, don’t use any of the Connect charge types (direct charges, destination charges, or separate charges and transfers).
            // Instead, use the aggregate payment model. In this model, the platform account receives the full payment from the buyer and then pays out to sellers after deducting any fees.
            // This means that all charge events will be sent to the platform account, not the connected accounts.
            $this->logger->info(sprintf('Ignoring event because it is coming from connected account - not platform account'));
            return 'Ignoring event - not from platform account';
        }

        $miraklCommercialOrderId = $this->findMiraklCommercialOrderId($charge);
        if (!$miraklCommercialOrderId) {
            $this->logger->info(sprintf('Ignoring event with no Mirakl Commercial Order ID for Stripe charge: %s', $charge->id));
            return 'Ignoring event with no Mirakl Commercial Order ID.';
        }

        $paymentMapping = $this->paymentMappingRepository->findOneByStripeChargeId($charge->id);

        if (
            null !== $paymentMapping
            && PaymentMapping::CANCELED === $paymentMapping->getStatus()
            && !(bool) ($charge->captured ?? false)
            && str_starts_with(
                $paymentMapping->getStatusReason() ?? '',
                PaymentMapping::INVALID_PAYMENT_REASON_PREFIX
            )
        ) {
            $this->logger->info(sprintf(
                'Ignoring event for rejected Stripe charge %s mapped to commercial order %s.',
                $charge->id,
                $miraklCommercialOrderId
            ));

            return 'Ignoring event for rejected Stripe charge.';
        }

        if ('failed' === $charge->status) {
            $status = $charge->status;
        } elseif (isset($charge->amount_refunded) && $charge->amount_refunded >= $charge->amount) {
            $status = PaymentMapping::CANCELED;
        } else {
            $status = isset($charge->captured) && $charge->captured ? PaymentMapping::CAPTURED : PaymentMapping::TO_CAPTURE;
        }

        if (!$paymentMapping) {
            // Failed or fully refunded charges cannot be candidates for a new order mapping.
            // They may still update an existing mapping below.
            if (in_array($status, ['failed', PaymentMapping::CANCELED], true)) {
                $this->logger->info(sprintf(
                    'Ignoring unusable Stripe charge %s for commercial order %s.',
                    $charge->id,
                    $miraklCommercialOrderId
                ));

                return 'Ignoring unusable Stripe charge.';
            }

            $paymentMapping = new PaymentMapping();
            $paymentMapping->setStripeChargeId($charge->id);
            $paymentMapping->setStripeAmount($charge->amount);
            $paymentMapping->setStripeCurrency($charge->currency ?? null);
            $paymentMapping->setStatus($status);
            $paymentMapping->setMiraklCommercialOrderId($miraklCommercialOrderId);

            // Verify an older rejected payment before acquiring the repository's
            // per-order advisory lock. Stripe retries must not hold that lock open.
            $existingMapping = $this->paymentMappingRepository->findOneByMiraklCommercialOrderId($miraklCommercialOrderId);
            $isPriorChargeCaptured = null;
            if (
                null !== $existingMapping
                && PaymentMapping::CANCELED === $existingMapping->getStatus()
                && str_starts_with(
                    $existingMapping->getStatusReason() ?? '',
                    PaymentMapping::INVALID_PAYMENT_REASON_PREFIX
                )
            ) {
                $isPriorChargeCaptured = $this->isMappedPaymentCaptured($existingMapping);
            }
            $existingForOrder = $this->paymentMappingRepository->persistIfCommercialOrderIsUnmapped(
                $paymentMapping,
                $isPriorChargeCaptured
            );
            if (null !== $existingForOrder) {
                $this->logger->info(sprintf(
                    'Ignoring event: payment mapping already exists for commercial order %s (existing charge: %s, event charge: %s)',
                    $miraklCommercialOrderId,
                    $existingForOrder->getStripeChargeId(),
                    $charge->id
                ));
                // Settled mappings cannot be displaced, so redelivery is pointless (and failing
                // responses would count against the endpoint's health).
                if (PaymentMapping::TO_CAPTURE !== $existingForOrder->getStatus()) {
                    return 'Ignoring event: payment mapping already exists for this commercial order.';
                }

                // Non-2xx so Stripe redelivers: the existing mapping may still be rejected during
                // Mirakl validation, after which this charge must be able to replace it.
                throw new WebhookProcessingException('Ignoring event: payment mapping already exists for this commercial order.', Response::HTTP_CONFLICT);
            }

            $message = 'Payment mapping created.';
        } else {
            // Reject if the event metadata tries to move this charge to a different commercial
            // order than the one already recorded. An attacker who controls a known charge can
            // otherwise shift a legitimate mapping to a victim order via a charge.updated event.
            $existingCommercialOrderId = $paymentMapping->getMiraklCommercialOrderId();
            if ($existingCommercialOrderId !== null && $existingCommercialOrderId !== $miraklCommercialOrderId) {
                $this->logger->info(sprintf(
                    'Ignoring event: charge %s is already mapped to commercial order %s, refusing reassignment to %s',
                    $charge->id,
                    $existingCommercialOrderId,
                    $miraklCommercialOrderId
                ));
                return 'Ignoring event: charge is already mapped to a different commercial order.';
            }
            $previousStatus = $paymentMapping->getStatus();
            $previousStatusReason = $paymentMapping->getStatusReason();
            $eventStatus = $status;
            // Stripe can deliver charge events out of order. A stale event must not
            // reopen an already captured payment or a fully refunded payment.
            if (PaymentMapping::CANCELED === $previousStatus
                && 'Stripe Charge fully refunded.' === $previousStatusReason
            ) {
                $status = PaymentMapping::CANCELED;
            } elseif (
                PaymentMapping::CAPTURED === $previousStatus
                && PaymentMapping::CANCELED !== $status
            ) {
                $status = PaymentMapping::CAPTURED;
            }

            $paymentMapping->setStripeAmount($charge->amount);
            $paymentMapping->setStripeCurrency($charge->currency ?? $paymentMapping->getStripeCurrency());
            $paymentMapping->setStatus($status);
            if (PaymentMapping::CANCELED === $status
                && 'Stripe Charge fully refunded.' !== $previousStatusReason
            ) {
                $paymentMapping->setStatusReason('Stripe Charge fully refunded.');
            } elseif (
                PaymentMapping::CAPTURED === $status
                && (PaymentMapping::CAPTURED !== $previousStatus || PaymentMapping::CAPTURED === $eventStatus)
                && !str_starts_with(
                    $previousStatusReason ?? '',
                    PaymentMapping::INVALID_PAYMENT_REASON_PREFIX
                )
                && !str_starts_with(
                    $previousStatusReason ?? '',
                    PaymentMapping::CAPTURED_INVALID_PAYMENT_REASON_PREFIX
                )
            ) {
                $paymentMapping->setStatusReason(null);
            }
            $paymentMapping->setMiraklCommercialOrderId($miraklCommercialOrderId);
            $this->paymentMappingRepository->flush();
            $message = 'Payment mapping updated.';
        }

        return $message;
    }

    private function handlePayoutFailedEvent(Event $event): string
    {
        $payout = $event->data->object;
        $stripePayoutId = $payout['id'];

        $stripePayout = $this->stripePayoutRepository->findOneByPayoutId($stripePayoutId);
        if (null === $stripePayout) {
            $this->logger->info(sprintf('Ignoring payout.failed event for unknown payout: %s', $stripePayoutId));

            return 'Ignoring payout.failed event for unknown payout.';
        }

        $failureCode = $payout['failure_code'] ?? 'unknown_code';
        $failureMessage = $payout['failure_message'] ?? 'Unknown failure reason';
        $statusReason = $failureCode . ': ' . $failureMessage;
        $stripePayout->setStatus(StripePayout::PAYOUT_FAILED);
        $stripePayout->setStatusReason($statusReason);

        $this->stripePayoutRepository->flush();

        $this->logger->info(sprintf('Payout %s marked as failed (code: %s).', $stripePayoutId, $failureCode));

        return 'Payout status updated to failed.';
    }

    private function isMappedPaymentCaptured(PaymentMapping $paymentMapping): ?bool
    {
        try {
            $paymentId = $paymentMapping->getStripeChargeId();
            if (str_starts_with($paymentId, 'pi_')) {
                $paymentIntent = $this->stripeClient->paymentIntentRetrieve($paymentId);
                if ('succeeded' === $paymentIntent->status) {
                    return true;
                }

                $charge = $this->stripeClient->resolveChargeFromPaymentIntent($paymentIntent);
            } else {
                $charge = $this->stripeClient->resolveCharge($paymentId);
            }

            // No Charge exists for this payment, so no money was ever captured.
            if (null === $charge) {
                return false;
            }

            return (bool) ($charge->captured ?? false);
        } catch (\Throwable $exception) {
            // The payment no longer exists on Stripe: there is nothing to protect,
            // so the mapping may be replaced by the new payment.
            if ($this->isMissingStripeResource($exception)) {
                return false;
            }

            $this->logger->warning('Could not verify whether a rejected mapped payment was captured; keeping its mapping.', [
                'payment_mapping_id' => $paymentMapping->getId(),
                'stripe_payment_id' => $paymentMapping->getStripeChargeId(),
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function isMissingStripeResource(\Throwable $exception): bool
    {
        if (!$exception instanceof InvalidRequestException) {
            return false;
        }

        return 404 === $exception->getHttpStatus()
            || 404 === $exception->getCode()
            || 'resource_missing' === ($exception->getError()?->code);
    }

    /**
     * @throws \Exception
     */
    private function findMiraklCommercialOrderId(\Stripe\Charge $charge): ?string
    {
        if (isset($charge->metadata[$this->metadataCommercialOrderId])) {
            if ('' === $charge->metadata[$this->metadataCommercialOrderId]) {
                $message = sprintf('%s is empty in Charge metadata.', $this->metadataCommercialOrderId);
                $this->logger->error($message);
                throw new WebhookProcessingException($message, Response::HTTP_BAD_REQUEST);
            }
            $metadataCommercialOrderId = $charge->metadata[$this->metadataCommercialOrderId];

            if (!is_array($metadataCommercialOrderId)) {
                $metadataCommercialOrderId = (array) $metadataCommercialOrderId;
            }

            return implode('', $metadataCommercialOrderId);
        }

        // Fallback to linked payment intent to see if it contains the metadata
        if (isset($charge->payment_intent)) {
            $paymentIntent = $charge->payment_intent;
            if (is_string($paymentIntent)) {
                $paymentIntent = $this->stripeClient->paymentIntentRetrieve($paymentIntent);
            }
            if (isset($paymentIntent->metadata[$this->metadataCommercialOrderId])) {
                if ('' === $paymentIntent->metadata[$this->metadataCommercialOrderId]) {
                    $message = sprintf('%s is empty in PaymentIntent.', $this->metadataCommercialOrderId);
                    $this->logger->error($message);
                    throw new WebhookProcessingException($message, Response::HTTP_BAD_REQUEST);
                }
                $metadataCommercialOrderId = $paymentIntent->metadata[$this->metadataCommercialOrderId];

                if (!is_array($metadataCommercialOrderId)) {
                    $metadataCommercialOrderId = (array) $metadataCommercialOrderId;
                }

                return implode('', $metadataCommercialOrderId);
            }
        }

        return null;
    }
}
