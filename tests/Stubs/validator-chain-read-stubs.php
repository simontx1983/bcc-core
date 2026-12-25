<?php
/**
 * ValidatorChainReadTest: a filter that answers with $GLOBALS['__bcc_vcr'],
 * and the provider bcc-core accepts for this contract. Separate process only.
 */

declare(strict_types=1);

namespace {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        return $hook === 'bcc.resolve.validator_chain_read' ? ($GLOBALS['__bcc_vcr'] ?? $value) : $value;
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics
    {
        /** @var list<array{string, string}> */
        public static array $recorded = [];

        public static function record(string $subsystem, string $event, int $count = 1): void
        {
            self::$recorded[] = [$subsystem, $event];
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @var list<string> */
        public static array $errors = [];

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            self::$errors[] = $message;
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorChainReadService implements \BCC\Core\Contracts\ValidatorChainReadInterface
    {
        public function chainNamesForPages(array $pageIds): array
        {
            return array_fill_keys($pageIds, 'Cosmos Hub');
        }
    }
}
