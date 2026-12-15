<?php

use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\MarketplaceConnection;

uses()->group('marketplace');

describe('MarketplaceSyncException', function () {
    it('membuat pesan untuk koneksi nonaktif', function () {
        $connection = new MarketplaceConnection(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        expect(MarketplaceSyncException::connectionInactive($connection)->getMessage())
            ->toBe('Marketplace connection [01ARZ3NDEKTSV4RRFFQ69G5FAV] is inactive.');
    });

    it('membungkus provider tidak didukung beserta previous exception', function () {
        $previous = new RuntimeException('missing adapter');
        $exception = MarketplaceSyncException::unsupportedProvider('other', $previous);

        expect($exception->getMessage())->toBe('Unsupported marketplace adapter [other].')
            ->and($exception->getPrevious())->toBe($previous);
    });

    it('membuat pesan alasan pesanan tidak valid', function () {
        expect(MarketplaceSyncException::invalidOrder('Invalid payload.')->getMessage())
            ->toBe('Invalid payload.');
    });

    it('membuat pesan cabang hilang', function () {
        $connection = new MarketplaceConnection(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        expect(MarketplaceSyncException::missingBranch($connection)->getMessage())
            ->toBe('Marketplace connection [01ARZ3NDEKTSV4RRFFQ69G5FAV] has no branch and its company has no available branch.');
    });

    it('membuat pesan ketidakcocokan perusahaan cabang', function () {
        $connection = new MarketplaceConnection(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        expect(MarketplaceSyncException::branchCompanyMismatch($connection)->getMessage())
            ->toBe('Marketplace connection [01ARZ3NDEKTSV4RRFFQ69G5FAV] branch does not belong to the connection company.');
    });

    it('membuat pesan kegagalan fetch', function () {
        $connection = new MarketplaceConnection(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']);

        expect(MarketplaceSyncException::fetchFailed($connection, 'timeout')->getMessage())
            ->toBe('Failed to fetch marketplace orders for connection [01ARZ3NDEKTSV4RRFFQ69G5FAV]: timeout');
    });
});
