<?php

namespace App\Tests\Command;

use App\Entity\PaymentMapping;
use App\Repository\PaymentMappingRepository;
use App\Service\MiraklClient;
use App\Tests\MiraklMockedHttpClient as MiraklMock;
use App\Tests\StripeMockedHttpClient as StripeMock;
use Hautelook\AliceBundle\PhpUnit\RecreateDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

class PaymentValidationCommandTest extends KernelTestCase
{
    use RecreateDatabaseTrait;

    protected $command;
    protected $commandTester;

    /**
     * @var PaymentMappingRepository
     */
    protected $paymentMappingRepository;

    /**
     * @var object|\Symfony\Component\Messenger\Transport\TransportInterface|null
     */
    protected $validateReceiver;

    /**
     * @var object|\Symfony\Component\Messenger\Transport\TransportInterface|null
     */
    protected $captureReceiver;

    /**
     * @var object|\Symfony\Component\Messenger\Transport\TransportInterface|null
     */
    protected $cancelReceiver;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $application = new Application($kernel);
        $this->command = $application->find('connector:validate:pending-debit');
        $this->commandTester = new CommandTester($this->command);

        $this->validateReceiver = static::getContainer()->get('messenger.transport.validate_mirakl_order');
        $this->captureReceiver = static::getContainer()->get('messenger.transport.capture_pending_payment');
        $this->cancelReceiver = static::getContainer()->get('messenger.transport.cancel_pending_payment');

        $this->paymentMappingRepository = static::getContainer()->get('doctrine')->getRepository(PaymentMapping::class);
    }

    private function executeCommand(?bool $pa01AfterCapture = null)
    {
        $this->validateReceiver->reset();
        $this->captureReceiver->reset();
        $this->cancelReceiver->reset();

        $command = $this->command;
        if (null !== $pa01AfterCapture) {
            $command = new \App\Command\PaymentValidationCommand(
                static::getContainer()->get(MessageBusInterface::class),
                static::getContainer()->get(MiraklClient::class),
                $this->paymentMappingRepository,
                $pa01AfterCapture
            );
            $command->setLogger(static::getContainer()->get('monolog.logger.pending_debit'));
        }

        $commandTester = new CommandTester($command);
        $commandTester->execute($command === $this->command ? ['command' => $command->getName()] : []);
        $this->assertEquals(0, $commandTester->getStatusCode());
    }

    private function mockPaymentMapping($commercialId, $paymentId, $amount, $status = PaymentMapping::TO_CAPTURE, string $currency = 'eur')
    {
        $mapping = new PaymentMapping();
        $mapping->setMiraklCommercialOrderId($commercialId);
        $mapping->setStripeChargeId($paymentId);
        $mapping->setStripeAmount($amount);
        $mapping->setStripeCurrency($currency);
        $mapping->setStatus($status);

        $this->paymentMappingRepository->persist($mapping);
        $this->paymentMappingRepository->flush();

        return $mapping;
    }

    public function testPendingValidationNoMapping()
    {
        // 2 pending debits but 0 mapping
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testPendingValidationWithMapping()
    {
        // 2 pending debits with a mapping
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            12345
        );
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_PARTIALLY_VALIDATED,
            StripeMock::PAYMENT_INTENT_STATUS_REQUIRES_CAPTURE,
            12345
        );
        $this->executeCommand();
        $this->assertCount(1, $messages = $this->validateReceiver->getSent());
        $this->assertCount(2, $messages[0]->getMessage()->getOrders());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testPendingValidationSkipsConflictedCommercialOrder(): void
    {
        // Two mappings for the same commercial order must not cause PA01 validation
        // with an arbitrarily selected transaction number.
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            'ch_conflict_one',
            12345
        );
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            'ch_conflict_two',
            12345
        );

        $this->executeCommand();

        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testPendingValidationSkipsCapturedPaymentRejectedAfterCapture(): void
    {
        // A captured payment rejected by validation needs manual remediation and must
        // not be sent through the same failing check on every cron run.
        $mapping = $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            StripeMock::CHARGE_STATUS_CAPTURED,
            12345,
            PaymentMapping::CAPTURED
        );
        $mapping->setStatusReason(
            PaymentMapping::CAPTURED_INVALID_PAYMENT_REASON_PREFIX.' Stripe and Mirakl currencies differ.'
        );
        $this->paymentMappingRepository->flush();

        $this->executeCommand();

        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testPendingValidationStillValidatesMappingRejectedBeforeCapture(): void
    {
        // Legacy rows rejected while the charge was still uncaptured keep the
        // uncaptured prefix. Once captured they must be validated again so a
        // transient rejection does not strand the order.
        $mapping = $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            StripeMock::CHARGE_STATUS_CAPTURED,
            12345,
            PaymentMapping::CAPTURED
        );
        $mapping->setStatusReason(
            PaymentMapping::INVALID_PAYMENT_REASON_PREFIX.' Stripe payment is not sufficient or usable.'
        );
        $this->paymentMappingRepository->flush();

        $this->executeCommand();

        $this->assertCount(1, $messages = $this->validateReceiver->getSent());
        $this->assertArrayHasKey(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            $messages[0]->getMessage()->getPaymentMappings()
        );
    }

    public function testCaptureForNonExistingOrder()
    {
        // 1 payment mapped to an order not created yet
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NOT_FOUND,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            8472
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureFullAmount()
    {
        // 1 payment mapped to a fully validated order
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_ALL_VALIDATED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(16944, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureDeductsRefusedServiceOrderFromHybridCommercialOrder(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_HYBRID_REFUSED_SERVICE,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            20000
        );

        $this->executeCommand();

        // The refused service is 12.34 + 1.12 + 1.34 + 1.56 + 1.78 = 18.14.
        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(18186, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureDoesNotWaitForServiceDebitValidation(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_HYBRID_WAITING_DEBIT_SERVICE,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            20000
        );

        $this->executeCommand();

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(20000, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureWaitsForServiceAcceptance(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_HYBRID_WAITING_ACCEPTANCE_SERVICE,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            20000
        );

        $this->executeCommand();

        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureChunksMoreThanOneHundredCommercialOrders(): void
    {
        for ($i = 0; $i < 101; ++$i) {
            $this->mockPaymentMapping(
                sprintf('bulk_commercial_order_%03d', $i),
                sprintf('ch_bulk_%03d', $i),
                100
            );
        }

        $this->executeCommand();

        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureAcceptedServiceOnlyCommercialOrder(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_SERVICE_ONLY,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            5000
        );

        $this->executeCommand();

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(5000, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureSkipsConflictedCommercialOrder(): void
    {
        // A duplicate mapping must not allow the capture pipeline to choose one
        // charge based on database row order.
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_ALL_VALIDATED,
            'ch_capture_conflict_one',
            16944
        );
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_ALL_VALIDATED,
            'ch_capture_conflict_two',
            1
        );

        $this->executeCommand();

        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureIncludingOperatorAmount()
    {
        // 1 payment mapped to a fully validated order and amount > total
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_ALL_VALIDATED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944 + 1234 // 1234 from operator order
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(16944 + 1234, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureOperatorAmountOnly()
    {
        // 1 payment mapped to a fully canceled order
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_CANCELED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            8472 + 1234 // 1234 from operator order
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(1234, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCapturePartialAmount()
    {
        // 1 payment mapped to a partially refused order
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_PARTIALLY_REFUSED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(8472, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureZeroDecimalCurrencyDeductsRefusedOrderInWholeUnits(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_JPY_PARTIALLY_REFUSED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            100,
            PaymentMapping::TO_CAPTURE,
            'jpy'
        );

        $this->executeCommand();

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertSame(60, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureSkipsPositiveAmountBelowAcceptedOrders(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_JPY_PARTIALLY_REFUSED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            80,
            PaymentMapping::TO_CAPTURE,
            'jpy'
        );

        $this->executeCommand();

        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    /** @dataProvider nonPositiveAcceptedOrders */
    public function testCaptureSkipsNonPositiveAcceptedOrder(string $commercialId, int $chargeAmount): void
    {
        $this->mockPaymentMapping(
            $commercialId,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            $chargeAmount,
            PaymentMapping::TO_CAPTURE,
            'jpy'
        );

        $this->executeCommand(true);

        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public static function nonPositiveAcceptedOrders(): array
    {
        return [
            'negative order offsets a positive order' => [MiraklMock::ORDER_COMMERCIAL_JPY_NEGATIVE_ACCEPTED, 10],
            'zero order accompanies a positive order' => [MiraklMock::ORDER_COMMERCIAL_JPY_ZERO_ACCEPTED, 60],
        ];
    }

    public function testInvalidZeroDecimalAbortedAmountDoesNotStopOtherCaptures(): void
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_JPY_FRACTIONAL_REFUSED,
            'ch_jpy_invalid',
            100,
            PaymentMapping::TO_CAPTURE,
            'jpy'
        );
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_JPY_PARTIALLY_REFUSED,
            'ch_jpy_valid',
            100,
            PaymentMapping::TO_CAPTURE,
            'jpy'
        );

        $this->executeCommand();

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertSame(60, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCancelPayment()
    {
        // 1 payment mapped to a canceled order
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_CANCELED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            8472
        );
        $this->executeCommand();
        $this->assertCount(0, $this->validateReceiver->getSent());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(1, $this->cancelReceiver->getSent());
    }

    public function testCaptureAfterPa01ForMultipleAcceptedOrders()
    {
        // The commercial order contains two accepted logistical orders.
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_ALL_VALIDATED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944
        );
        $this->executeCommand(true);

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(16944, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testPendingValidationAfterPa01UsesCapturedMappings()
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_PARTIALLY_VALIDATED,
            StripeMock::PAYMENT_INTENT_STATUS_REQUIRES_CAPTURE,
            16944,
            PaymentMapping::CAPTURED
        );
        $this->executeCommand(true);

        $this->assertCount(1, $messages = $this->validateReceiver->getSent());
        $this->assertCount(1, $messages[0]->getMessage()->getOrders());
        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureAfterPa01DeductsRefusedOrders()
    {
        // The commercial order contains one accepted order and one refused order.
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_PARTIALLY_REFUSED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944
        );
        $this->executeCommand(true);

        $this->assertCount(1, $messages = $this->captureReceiver->getSent());
        $this->assertEquals(8472, $messages[0]->getMessage()->getAmount());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }

    public function testCaptureAfterPa01SkipsWaitingAcceptanceOrders()
    {
        $this->mockPaymentMapping(
            MiraklMock::ORDER_COMMERCIAL_NONE_VALIDATED,
            StripeMock::CHARGE_STATUS_AUTHORIZED,
            16944
        );
        $this->executeCommand(true);

        $this->assertCount(0, $this->captureReceiver->getSent());
        $this->assertCount(0, $this->cancelReceiver->getSent());
    }
}
