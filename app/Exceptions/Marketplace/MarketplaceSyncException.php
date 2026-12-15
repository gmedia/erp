<?php

declare(strict_types=1);

namespace App\Exceptions\Marketplace;

use App\Models\MarketplaceConnection;
use RuntimeException;
use Throwable;

/**
 * Galat domain sinkronisasi marketplace (T6C-MKT-PR2, #1461).
 *
 * Pesan dibuat jelas dan tidak memuat kredensial/rahasia koneksi.
 */
class MarketplaceSyncException extends RuntimeException
{
    public static function connectionInactive(MarketplaceConnection $connection): self
    {
        return new self("Marketplace connection [{$connection->ulid}] is inactive.");
    }

    public static function unsupportedProvider(string $provider, ?Throwable $previous = null): self
    {
        return new self("Unsupported marketplace adapter [{$provider}].", 0, $previous);
    }

    public static function invalidOrder(string $reason): self
    {
        return new self($reason);
    }

    public static function missingBranch(MarketplaceConnection $connection): self
    {
        return new self(
            "Marketplace connection [{$connection->ulid}] has no branch and its company has no available branch.",
        );
    }

    public static function branchCompanyMismatch(MarketplaceConnection $connection): self
    {
        return new self(
            "Marketplace connection [{$connection->ulid}] branch does not belong to the connection company.",
        );
    }

    public static function fetchFailed(MarketplaceConnection $connection, string $reason): self
    {
        return new self(
            "Failed to fetch marketplace orders for connection [{$connection->ulid}]: {$reason}",
        );
    }
}
