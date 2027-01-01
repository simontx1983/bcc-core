<?php

namespace BCC\Core\NullServices;

use BCC\Core\Contracts\ValidatorChainReadInterface;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * No-op implementation returned when bcc-trust is not active.
 *
 * Results then carry no chain name; nothing else changes.
 */
final class NullValidatorChainRead implements ValidatorChainReadInterface
{
    public function chainNamesForPages(array $pageIds): array
    {
        \BCC\Core\Observability\DegradationMetrics::record('null_validator_chain_read', 'activation');
        return [];
    }
}
