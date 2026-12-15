<?php

namespace App\Services\Optical;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Reads the optical POS (optical-new) exclusively over its authenticated HTTP API (/api/v1/accounting/*).
 * No direct database connection is used.
 */
class OpticalApiClient implements OpticalSource
{
    public function isConfigured(): bool
    {
        return filled(config('optical.api_base_url')) && filled(config('optical.api_token'));
    }

    public function problem(): ?string
    {
        if (! $this->isConfigured()) {
            return 'The optical-new API is not configured (set OPTICAL_API_BASE_URL and OPTICAL_API_TOKEN).';
        }

        try {
            $response = $this->client()->get('orders', ['page_size' => 1]);
            if ($response->successful()) {
                return null;
            }

            return 'Optical-new API returned HTTP '.$response->status().'.';
        } catch (Throwable $e) {
            return 'The optical-new API cannot be reached: '.$e->getMessage();
        }
    }

    public function label(): ?string
    {
        $baseUrl = (string) config('optical.api_base_url');

        return $baseUrl !== '' ? $baseUrl : null;
    }

    public function each(string $stream, array $filters, callable $callback, ?callable $afterPage = null): int
    {
        $endpoint = match ($stream) {
            'users' => 'users',
            'clients' => 'clients',
            'suppliers' => 'suppliers',
            'payments' => 'payments',
            'orders' => 'orders',
            'receipts' => 'inventory/receipts',
            'movements' => 'inventory/movements',
            default => throw new InvalidArgumentException("Unknown optical stream [{$stream}]."),
        };

        $query = ['page_size' => 100];
        if ($stream === 'orders') {
            $query['include_open'] = 1;
            $query['with_deleted'] = 1;
        }
        if ($stream === 'payments') {
            $query['with_deleted'] = 1;
        }
        if (($filters['since'] ?? null) instanceof CarbonInterface) {
            $query['updated_since'] = $filters['since']->toIso8601String();
        }
        if (filled($filters['from'] ?? null)) {
            $query['from'] = (string) $filters['from'];
        }

        $count = 0;
        $page = 1;
        do {
            $response = $this->client()->get($endpoint, [...$query, 'page' => $page])->throw();
            $body = $response->json();
            $records = (array) ($body['data'] ?? []);

            foreach ($records as $record) {
                $count++;
                if ($callback($record) === false) {
                    return $count;
                }
            }

            if ($afterPage && $afterPage() === false) {
                break;
            }

            $lastPage = (int) ($body['meta']['last_page'] ?? 1);
            $page++;
        } while ($page <= $lastPage && $records !== []);

        return $count;
    }

    public function ordersById(array $ids): array
    {
        $ids = $this->ids($ids);
        if ($ids === [] || ! $this->isConfigured()) {
            return [];
        }

        $records = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $response = $this->client()->get('orders', [
                'include_open' => 1,
                'with_deleted' => 1,
                'ids' => implode(',', $chunk),
                'page_size' => 100,
            ])->throw();

            foreach ((array) $response->json('data', []) as $row) {
                $records[] = $row;
            }
        }

        return $records;
    }

    public function paymentsById(array $ids): array
    {
        $ids = $this->ids($ids);
        if ($ids === [] || ! $this->isConfigured()) {
            return [];
        }

        $records = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $response = $this->client()->get('payments', [
                'with_deleted' => 1,
                'ids' => implode(',', $chunk),
                'page_size' => 100,
            ])->throw();

            foreach ((array) $response->json('data', []) as $row) {
                $records[] = $row;
            }
        }

        return $records;
    }

    public function stockSummary(): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('The optical-new API is not configured.');
        }

        $response = $this->client()->get('inventory/stock-summary')->throw();

        return (array) $response->json('data', []);
    }

    public function services(): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        $response = $this->client()->get('services')->throw();

        return (array) $response->json('data', []);
    }

    public function passwordMatches(int $opticalUserId, string $password): ?bool
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = $this->client()->post("users/{$opticalUserId}/check-password", [
                'password' => $password,
            ]);

            if (! $response->successful()) {
                return null;
            }

            return (bool) $response->json('valid', false);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public function catalogItems(): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        try {
            $response = $this->client()->get('catalog');
            if (! $response->successful()) {
                return [];
            }

            return (array) $response->json('data', []);
        } catch (Throwable) {
            return [];
        }
    }

    public function findOrderBySlip(string $slipNo): ?array
    {
        $slipNo = trim($slipNo);
        if ($slipNo === '' || ! $this->isConfigured()) {
            return null;
        }

        try {
            $response = $this->client()->get('orders', [
                'include_open' => 1,
                'ts_no' => $slipNo,
                'page_size' => 1,
            ]);

            if (! $response->successful()) {
                return null;
            }

            $first = $response->json('data.0');

            return is_array($first) ? $first : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function unbilledOrders(array $filters = []): array
    {
        if (! $this->isConfigured()) {
            return ['orders' => [], 'total' => 0];
        }

        try {
            $query = [
                'include_open' => 1,
                'page_size' => max(1, min(100, (int) ($filters['limit'] ?? 50))),
            ];

            $search = trim((string) ($filters['search'] ?? ''));
            if ($search !== '') {
                $query['search'] = $search;
            }

            $branch = trim((string) ($filters['branch'] ?? ''));
            if ($branch !== '') {
                $query['branch'] = $branch;
            }

            $excludeIds = $this->ids((array) ($filters['exclude_ids'] ?? []));
            if ($excludeIds !== []) {
                $query['exclude_ids'] = implode(',', $excludeIds);
            }

            $excludeSlips = array_values(array_unique(array_filter(array_map(
                fn ($s) => trim((string) $s),
                (array) ($filters['exclude_slips'] ?? [])
            ))));
            if ($excludeSlips !== []) {
                $query['exclude_slips'] = implode(',', $excludeSlips);
            }

            $entityCode = trim((string) ($filters['entity_code'] ?? ''));
            $opticalMap = trim((string) ($filters['optical_map'] ?? ''));
            if ($entityCode !== '') {
                $wholesaleEntity = (string) config('optical.wholesale_entity', 'JAM_OPTICUS');
                $branchMap = (array) config('optical.branch_entities', []);
                $defaultBranchEntity = (string) config('optical.default_branch_entity', 'A_JAMORA');

                $matchingBranches = [];
                foreach ($branchMap as $branchKey => $mappedCode) {
                    if ($mappedCode === $entityCode) {
                        $matchingBranches[] = strtolower(trim((string) $branchKey));
                    }
                }
                if ($opticalMap !== '' && strtolower($opticalMap) !== 'wholesale') {
                    $matchingBranches[] = strtolower($opticalMap);
                }
                $matchingBranches = array_values(array_unique(array_filter($matchingBranches)));

                if ($entityCode === $wholesaleEntity || strtolower($opticalMap) === 'wholesale') {
                    $query['wholesale_or_branches'] = implode(',', $matchingBranches);
                } else {
                    if ($matchingBranches !== []) {
                        $query['branches'] = implode(',', $matchingBranches);
                    }
                    if ($entityCode === $defaultBranchEntity) {
                        $allMapped = array_values(array_unique(array_map(
                            fn ($k) => strtolower(trim((string) $k)),
                            array_keys($branchMap)
                        )));
                        $query['include_default_branch'] = 1;
                        if ($allMapped !== []) {
                            $query['default_branch_exclude'] = implode(',', $allMapped);
                        }
                    } elseif ($matchingBranches === []) {
                        return ['orders' => [], 'total' => 0];
                    }
                }
            }

            $response = $this->client()->get('orders', $query);
            if (! $response->successful()) {
                return ['orders' => [], 'total' => 0];
            }

            $orders = (array) $response->json('data', []);
            $total = (int) $response->json('meta.total', count($orders));

            return [
                'orders' => $orders,
                'total' => $total,
            ];
        } catch (Throwable) {
            return ['orders' => [], 'total' => 0];
        }
    }

    protected function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('optical.api_base_url'), '/');

        return Http::baseUrl($baseUrl.'/api/v1/accounting')
            ->withToken((string) config('optical.api_token'))
            ->acceptJson()
            ->timeout((int) config('optical.api_timeout', 10));
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    protected function ids(array $ids): array
    {
        return collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
}
