<?php

/**
 * Stub de l'exception du module ps_mcp_server, absente des tests (le module n'est pas installé).
 */

namespace PrestaShop\Module\PsMcpServer\Server\Exceptions;

if (!\class_exists(PsMcpToolCallException::class)) {
    class PsMcpToolCallException extends \RuntimeException
    {
    }
}
