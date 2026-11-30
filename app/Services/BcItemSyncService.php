<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class BcItemSyncService
{
    public function refreshMissing(): array
    {
        $result = [
            'available' => 0,
            'inserted' => 0,
            'updated' => 0,
            'failed' => 0,
            'error' => null,
        ];

        $cfg = config('services.nav');
        if (empty($cfg['api_key'])) {
            $result['error'] = 'NAV API key is not configured (NAV_API_KEY).';
            return $result;
        }

        try {
            $rows = $this->fetchItems($cfg);
            $eligible = collect($rows)->filter(function ($row) {
                $code = trim((string) ($row['itemNo'] ?? ''));
                return preg_match('/^[JK]/i', $code) === 1;
            })->values();

            $result['available'] = $eligible->count();
            if ($eligible->isEmpty()) {
                return $result;
            }

            $codes = $eligible->pluck('itemNo')
                ->map(fn ($code) => trim((string) $code))
                ->filter()
                ->unique()
                ->values();

            $existingCodes = DB::table('items')
                ->whereIn('code', $codes)
                ->pluck('code')
                ->map(fn ($code) => trim((string) $code))
                ->all();

            $now = now();
            $upsertRows = [];
            foreach ($eligible as $row) {
                $code = trim((string) ($row['itemNo'] ?? ''));
                if ($code === '') {
                    continue;
                }

                $uom = Str::limit(trim((string) ($row['salesUnitOfMeasure'] ?? $row['baseUnitOfMeasure'] ?? '')), 10, '');
                $factor = 1;
                foreach (($row['unitsOfMeasure'] ?? []) as $unit) {
                    if (strcasecmp(trim((string) ($unit['code'] ?? '')), $uom) === 0) {
                        $factor = (float) ($unit['StandardUnitConversionFactor'] ?? 1);
                        break;
                    }
                }

                $barcode = trim((string) ($row['barcodeNo'] ?? ''));
                $upsertRows[] = [
                    'code' => $code,
                    'barcode' => strcasecmp($barcode, 'BLANK') === 0 ? '' : $barcode,
                    'description' => Str::limit(trim((string) ($row['description'] ?? $code)), 50, ''),
                    'unit_of_measure' => $uom ?: null,
                    'qty_per_unit_of_measure' => $factor > 0 ? $factor : 1,
                    'unit_count_per_crate' => 0,
                    'blocked' => !empty($row['blocked']) || !empty($row['salesBlocked']) ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($upsertRows, 100) as $chunk) {
                DB::table('items')->upsert(
                    $chunk,
                    ['code'],
                    ['barcode', 'description', 'unit_of_measure', 'qty_per_unit_of_measure', 'blocked', 'updated_at']
                );
            }

            $syncedCodes = collect($upsertRows)->pluck('code')->all();
            $result['inserted'] = count(array_diff($syncedCodes, $existingCodes));
            $result['updated'] = count(array_intersect($syncedCodes, $existingCodes));
            $result['failed'] = max(
                0,
                $result['available'] - $result['inserted'] - $result['updated']
            );
        } catch (\Throwable $e) {
            Log::error('BC item sync failed', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'url' => rtrim((string) ($cfg['base_url'] ?? ''), '/') . '/api/items',
            ]);
            $result['failed'] = max(
                0,
                $result['available'] - $result['inserted'] - $result['updated']
            );
            $result['error'] = 'BC240 item sync failed: ' . $e->getMessage();
        }

        return $result;
    }

    private function fetchItems(array $cfg): array
    {
        $rows = [];
        $page = 1;

        do {
            $response = Http::withHeaders([
                'accept' => 'application/json',
                'x-api-key' => $cfg['api_key'],
            ])->withOptions(['verify' => $this->sslVerifyOption($cfg)])
                ->timeout((int) $cfg['timeout'])
                ->get(rtrim($cfg['base_url'], '/') . '/api/items', [
                    'company' => $cfg['company'],
                    'limit' => 100,
                    'page' => $page,
                ]);

            if (!$response->successful()) {
                throw new \RuntimeException('NAV API returned HTTP ' . $response->status());
            }

            $json = $response->json();
            $rows = array_merge($rows, (array) ($json['data'] ?? []));
            $hasNext = !empty($json['hasNext']);
            $page++;
        } while ($hasNext);

        return $rows;
    }

    private function sslVerifyOption(array $cfg)
    {
        if (!empty($cfg['ca_bundle'])) {
            return $cfg['ca_bundle'];
        }

        return filter_var($cfg['verify_ssl'], FILTER_VALIDATE_BOOLEAN);
    }
}
