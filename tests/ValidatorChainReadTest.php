<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Contracts\ValidatorChainReadInterface;
use BCC\Core\Log\Logger;
use BCC\Core\NullServices\NullValidatorChainRead;
use BCC\Core\ServiceLocator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The chain of a validator page: bcc-trust's service when it is there, no names when it isn't. */
#[CoversClass(ServiceLocator::class)]
#[CoversClass(NullValidatorChainRead::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorChainReadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/validator-chain-read-stubs.php';
    }

    public function testBccTrustsServiceAnswers(): void
    {
        $GLOBALS['__bcc_vcr'] = new \BCC\Trust\Onchain\Services\ValidatorChainReadService();

        self::assertSame([7 => 'Cosmos Hub'], ServiceLocator::resolveValidatorChainRead()->chainNamesForPages([7]));
        self::assertTrue(ServiceLocator::hasRealService(ValidatorChainReadInterface::class));
    }

    public function testWithoutAProviderThereAreNoNames(): void
    {
        $service = ServiceLocator::resolveValidatorChainRead();

        self::assertInstanceOf(NullValidatorChainRead::class, $service);
        self::assertSame([], $service->chainNamesForPages([7]));
    }

    public function testAnotherProviderIsRefused(): void
    {
        $GLOBALS['__bcc_vcr'] = new class () implements ValidatorChainReadInterface {
            public function chainNamesForPages(array $pageIds): array
            {
                return array_fill_keys($pageIds, 'Somewhere');
            }
        };

        self::assertSame([], ServiceLocator::resolveValidatorChainRead()->chainNamesForPages([7]));
        self::assertCount(1, Logger::$errors);
    }

    /** freeze() logs an error when a contract is missing from one of the maps. */
    public function testTheContractIsInEveryMap(): void
    {
        ServiceLocator::freeze();

        self::assertSame([], Logger::$errors);
    }
}
