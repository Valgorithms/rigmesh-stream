<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Capture;

use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Detects virtual / indirect display driver (IDD) displays and deterministically
 * selects a capture target with strict virtual-display-only enforcement.
 *
 * Accepts sanitized display descriptor arrays, Windows PowerShell/CIM JSON output,
 * or Linux xrandr/DRM connector output. Cross-OS safe; never invokes legacy tools.
 */
final class VirtualDisplayDetector
{
    /** @var list<string> */
    private const array VIRTUAL_PATTERNS = [
        '/indirect[\s_-]+display/i',
        '/\biddsampledriver\b/i',
        '/\bidd[\s_-]+(?:sample[\s_-]+)?driver\b/i',
        '/\bvirtual[\s_-]+display\b/i',
        '/\bvirtual[\s_-]+monitor\b/i',
        '/\bparsec[\s_-]+virtual\b/i',
        '/\bsunshine[\s_-]+virtual\b/i',
        '/\bvirtual(?:-\d+|\d+)\b/i',
        '/\bvkms\b/i',
        '/\bdummy\b/i',
        '/\busbmmidd\b/i',
        '/\bmttvdd\b/i',
        '/\bvirtual[\s_-]*dd\b/i',
    ];

    /** @var list<string> */
    private const array DESCRIPTOR_TEXT_KEYS = [
        'name',
        'adapter',
        'driver',
        'description',
        'device_name',
        'device_id',
        'connector',
        'hardware_id',
        'friendly_name',
        'pnp_device_id',
        'instance_name',
        'monitor_name',
    ];

    public static function matchesVirtualPattern(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        foreach (self::VIRTUAL_PATTERNS as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $display
     */
    public static function isVirtualDescriptor(array $display): bool
    {
        if (array_key_exists('is_virtual', $display) && is_bool($display['is_virtual'])) {
            return $display['is_virtual'];
        }

        foreach (self::DESCRIPTOR_TEXT_KEYS as $key) {
            $raw = $display[$key] ?? null;
            if (is_string($raw) && self::matchesVirtualPattern($raw)) {
                return true;
            }
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (is_string($item) && self::matchesVirtualPattern($item)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $displays
     * @return list<array{index: int, name: string, adapter: string, is_virtual: bool, provenance: string}>
     */
    public static function normalizeDisplays(
        array $displays,
        Provenance $defaultProvenance = Provenance::Untested,
    ): array {
        $normalized = [];
        $seq = 0;

        foreach ($displays as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            /** @var array<string, mixed> $entry */
            $rawIdx = $entry['index'] ?? ($entry['display_index'] ?? null);
            $index = $seq;
            if (is_int($rawIdx) && $rawIdx >= 0) {
                $index = $rawIdx;
            } elseif (is_string($rawIdx) && preg_match('/^\d+$/', trim($rawIdx)) === 1) {
                $index = (int) trim($rawIdx);
            }
            $seq++;

            $name = self::extractTextField($entry, ['name', 'friendly_name', 'connector', 'device_name', 'description']);
            $adapter = self::extractTextField($entry, ['adapter', 'driver', 'hardware_id', 'pnp_device_id']);
            $rawProv = isset($entry['provenance']) && is_string($entry['provenance']) ? $entry['provenance'] : '';
            $prov = Provenance::tryFrom($rawProv) ?? $defaultProvenance;

            $normalized[] = [
                'index' => $index,
                'name' => PrivacySanitizer::sanitizeString($name),
                'adapter' => PrivacySanitizer::sanitizeString($adapter),
                'is_virtual' => self::isVirtualDescriptor($entry),
                'provenance' => $prov->value,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return $normalized;
    }

    /**
     * Parses Windows PowerShell/CIM JSON output (single object or array of objects)
     * into sanitized display descriptors.
     *
     * @return list<array{index: int, name: string, adapter: string, is_virtual: bool, provenance: string}>
     */
    public static function parsePowerShellJson(
        string $jsonOutput,
        Provenance $provenance = Provenance::Measured,
    ): array {
        $trimmed = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $jsonOutput));
        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return [];
        }

        $items = array_is_list($decoded) ? $decoded : [$decoded];
        $descriptors = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $lower = [];
            foreach ($item as $k => $v) {
                if (is_string($k)) {
                    $lower[strtolower($k)] = $v;
                }
            }

            $desc = [
                'name' => self::flattenText($lower['name'] ?? ($lower['friendlyname'] ?? ($lower['friendly_name'] ?? ''))),
                'description' => self::flattenText($lower['description'] ?? ''),
                'adapter' => self::flattenText($lower['adapter'] ?? ($lower['adapterstring'] ?? '')),
                'driver' => self::flattenText($lower['driver'] ?? ($lower['driverprovider'] ?? '')),
                'device_name' => self::flattenText($lower['devicename'] ?? ($lower['device_name'] ?? '')),
                'device_id' => self::flattenText($lower['deviceid'] ?? ($lower['device_id'] ?? '')),
                'pnp_device_id' => self::flattenText($lower['pnpdeviceid'] ?? ($lower['pnp_device_id'] ?? '')),
                'hardware_id' => self::flattenText($lower['hardwareid'] ?? ($lower['hardware_id'] ?? '')),
                'instance_name' => self::flattenText($lower['instancename'] ?? ($lower['instance_name'] ?? '')),
                'connector' => self::flattenText($lower['connector'] ?? ''),
                'provenance' => $provenance->value,
            ];

            $rawIdx = $lower['displayindex'] ?? ($lower['display_index'] ?? ($lower['index'] ?? null));
            if ($rawIdx !== null) {
                $desc['index'] = $rawIdx;
            }

            $rawVirtual = $lower['isvirtual'] ?? ($lower['is_virtual'] ?? null);
            if (is_bool($rawVirtual)) {
                $desc['is_virtual'] = $rawVirtual;
            }

            $descriptors[] = $desc;
        }

        return self::normalizeDisplays($descriptors, $provenance);
    }

    /**
     * Parses Linux xrandr output (CRLF-safe) into sanitized connected display descriptors.
     *
     * @return list<array{index: int, name: string, adapter: string, is_virtual: bool, provenance: string}>
     */
    public static function parseXrandrOutput(
        string $output,
        Provenance $provenance = Provenance::Measured,
    ): array {
        $lines = preg_split('/\r?\n/', $output) ?: [];
        $descriptors = [];
        $idx = 0;

        foreach ($lines as $line) {
            if (preg_match('/^(\S+)\s+connected(?:\s+primary)?(?:\s+(\d+x\d+\+\d+\+\d+))?(?:\s+(.*))?\r?$/', trim($line), $m) !== 1) {
                continue;
            }

            $connector = $m[1];
            $tail = isset($m[3]) ? trim($m[3]) : '';
            $descriptors[] = [
                'index' => $idx++,
                'name' => $connector,
                'connector' => $connector,
                'description' => $tail,
                'provenance' => $provenance->value,
            ];
        }

        return self::normalizeDisplays($descriptors, $provenance);
    }

    /**
     * Parses Linux DRM connector status lines (CRLF-safe) into sanitized connected display descriptors.
     *
     * @return list<array{index: int, name: string, adapter: string, is_virtual: bool, provenance: string}>
     */
    public static function parseLinuxDrmOutput(
        string $output,
        Provenance $provenance = Provenance::Measured,
    ): array {
        $lines = preg_split('/\r?\n/', $output) ?: [];
        $descriptors = [];
        $idx = 0;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^(?:.*\/)?(card\d+-[^\s:\/]+)(?:\/status)?[\s:]+connected(?:\s+\(?([^)\r\n]+)\)?)?\s*\r?$/i', $trimmed, $m) !== 1) {
                continue;
            }

            $connector = $m[1];
            $driver = isset($m[2]) ? trim($m[2]) : '';
            $descriptors[] = [
                'index' => $idx++,
                'name' => $connector,
                'connector' => $connector,
                'driver' => $driver,
                'adapter' => $driver,
                'provenance' => $provenance->value,
            ];
        }

        return self::normalizeDisplays($descriptors, $provenance);
    }

    /**
     * Deterministically selects a capture display index.
     *
     * When $virtualDisplayOnly is true, explicitly refuses (ok: false) if no virtual/IDD
     * display is present or if the requested index refers to a physical display.
     * Never silently falls back to a physical monitor.
     *
     * @param array<int|string, mixed> $displays
     * @return array{ok: bool, display_index: int|null, is_virtual: bool, reason: string, provenance: string}
     */
    public static function selectDisplay(
        array $displays,
        ?int $requestedIndex = null,
        bool $virtualDisplayOnly = false,
    ): array {
        $normalized = self::normalizeDisplays($displays, Provenance::Untested);
        $fallbackProvenance = self::commonProvenance($normalized);

        if ($requestedIndex !== null && $requestedIndex < 0) {
            return [
                'ok' => false,
                'display_index' => null,
                'is_virtual' => false,
                'reason' => "Invalid display index {$requestedIndex}: must be a non-negative integer.",
                'provenance' => $fallbackProvenance,
            ];
        }

        if ($normalized === []) {
            return [
                'ok' => false,
                'display_index' => null,
                'is_virtual' => false,
                'reason' => $virtualDisplayOnly
                    ? 'Virtual display required, but no displays were detected; refusing fallback to physical monitor.'
                    : 'No displays were detected.',
                'provenance' => $fallbackProvenance,
            ];
        }

        if ($requestedIndex !== null) {
            $match = null;
            foreach ($normalized as $display) {
                if ($display['index'] === $requestedIndex) {
                    $match = $display;
                    break;
                }
            }

            if ($match === null) {
                return [
                    'ok' => false,
                    'display_index' => null,
                    'is_virtual' => false,
                    'reason' => "Requested display index {$requestedIndex} was not found among detected displays.",
                    'provenance' => $fallbackProvenance,
                ];
            }

            if ($virtualDisplayOnly && !$match['is_virtual']) {
                return [
                    'ok' => false,
                    'display_index' => null,
                    'is_virtual' => false,
                    'reason' => "Requested display index {$requestedIndex} is physical, but virtual-display-only mode is required.",
                    'provenance' => $match['provenance'],
                ];
            }

            return [
                'ok' => true,
                'display_index' => $match['index'],
                'is_virtual' => $match['is_virtual'],
                'reason' => $match['is_virtual']
                    ? "Selected requested virtual display index {$match['index']}."
                    : "Selected requested display index {$match['index']}.",
                'provenance' => $match['provenance'],
            ];
        }

        if ($virtualDisplayOnly) {
            foreach ($normalized as $display) {
                if ($display['is_virtual']) {
                    return [
                        'ok' => true,
                        'display_index' => $display['index'],
                        'is_virtual' => true,
                        'reason' => "Selected virtual display index {$display['index']}.",
                        'provenance' => $display['provenance'],
                    ];
                }
            }

            return [
                'ok' => false,
                'display_index' => null,
                'is_virtual' => false,
                'reason' => 'Virtual display required, but no virtual/IDD display was detected; refusing fallback to physical monitor.',
                'provenance' => $fallbackProvenance,
            ];
        }

        $first = $normalized[0];

        return [
            'ok' => true,
            'display_index' => $first['index'],
            'is_virtual' => $first['is_virtual'],
            'reason' => $first['is_virtual']
                ? "Selected default virtual display index {$first['index']}."
                : "Selected default display index {$first['index']}.",
            'provenance' => $first['provenance'],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $keys
     */
    private static function extractTextField(array $entry, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $entry)) {
                continue;
            }
            $text = self::flattenText($entry[$key]);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private static function flattenText(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $parts[] = trim($item);
                }
            }

            return implode(' ', $parts);
        }

        return '';
    }

    /**
     * @param list<array{index: int, name: string, adapter: string, is_virtual: bool, provenance: string}> $displays
     */
    private static function commonProvenance(array $displays): string
    {
        if ($displays === []) {
            return Provenance::Untested->value;
        }

        $first = $displays[0]['provenance'];
        foreach ($displays as $display) {
            if ($display['provenance'] !== $first) {
                return Provenance::Untested->value;
            }
        }

        return $first;
    }
}
