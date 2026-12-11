<?php

namespace Wpae\Telemetry;

final class ExportProperties
{
    public static function base($export)
    {
        $options = self::options($export);
        $postTypes = self::postTypes($options);
        $properties = [
            'export_id' => (int) $export->id,
            'post_type' => implode(',', $postTypes),
            'export_format' => self::format($options),
        ];
        if (in_array('product', $postTypes, true) || in_array('product_variation', $postTypes, true)) {
            $mode = empty($options['export_variations']) ? 1 : $options['export_variations'];
            $modes = [1 => 'parents_and_variations', 2 => 'variations_only', 3 => 'parents_only'];
            if (in_array($mode, [1, '1', 2, '2', 3, '3'], true)) {
                $properties['product_variations'] = $modes[$mode];
            }
        }

        return $properties + self::features($export, $options);
    }

    public static function wizard($export, array $options)
    {
        $row = (object) ['id' => $export->id ?? ($options['update_previous'] ?? 0), 'options' => $options];
        if (isset($export->scheduled)) {
            $row->scheduled = $export->scheduled;
        }
        $properties = self::base($row);
        return array_filter($properties, function ($value, $key) {
            return $key === 'export_id' ? $value > 0 : $value !== 'unknown';
        }, ARRAY_FILTER_USE_BOTH);
    }

    public static function completed($export, $trigger, $duration)
    {
        return self::base($export) + [
            'trigger' => $trigger,
            'records_total' => max(0, (int) ($export->exported ?? 0)),
            'duration_s' => $duration === null ? null : max(0, round($duration, 3)),
        ];
    }

    public static function inventory($exports)
    {
        $result = ['export_count' => 0, 'exports_by_post_type' => [], 'export_formats' => [], 'scheduled_export_count' => 0];
        foreach ($exports as $export) {
            if (!empty($export->parent_id)) {
                continue;
            }
            $result['export_count']++;
            $options = self::options($export);
            foreach (self::postTypes($options) as $type) {
                $result['exports_by_post_type'][$type] = ($result['exports_by_post_type'][$type] ?? 0) + 1;
            }
            $format = self::format($options);
            $result['export_formats'][$format] = ($result['export_formats'][$format] ?? 0) + 1;
            if (!empty($export->scheduled) || !empty($options['is_scheduled']) || !empty($options['scheduling_enable'])) {
                $result['scheduled_export_count']++;
            }
        }

        $result['exports_by_post_type'] = (object) $result['exports_by_post_type'];
        $result['export_formats'] = (object) $result['export_formats'];

        return $result;
    }

    private static function features($export, array $options)
    {
        $props = [];
        if (isset($options['ids']) && is_array($options['ids'])) {
            $props['fields_count'] = count($options['ids']);
        }

        $format = $options['export_to'] ?? null;

        if (self::flag($options['is_generate_import'] ?? null) === true) {
            $props['export_target'] = 'bundle';
        } elseif (is_string($format) && $format !== '') {
            $props['export_target'] = in_array($format, ['csv', 'xml', 'xls', 'xlsx'], true) ? 'file' : 'other';
        }
        $split = self::flag($options['split_large_exports'] ?? null);
        if ($split !== null) {
            $props['split_files'] = $split;
        }

        // 1 = Automatic Scheduling, 2 = manual cron; legacy schedules also
        // persist a period on the row or use the is_scheduled checkbox.
        $schedule = $options['scheduling_enable'] ?? null;
        $automatic = in_array($schedule, [1, '1', 2, '2', true], true);
        $legacy = self::flag($options['is_scheduled'] ?? null);
        if ($automatic || $legacy === true || !empty($export->scheduled)) {
            $props['scheduled'] = true;
        } elseif (self::flag($schedule) === false || $legacy === false || isset($export->scheduled)) {
            $props['scheduled'] = false;
        }

        return $props;
    }

    private static function flag($value)
    {
        if (in_array($value, [1, '1', true], true)) return true;
        if (in_array($value, [0, '0', false, ''], true)) return false;
        return null;
    }


    private static function format(array $options)
    {
        $format = $options['export_to'] ?? '';
        if ($format === 'csv' && !empty($options['export_to_sheet'])) {
            $format = $options['export_to_sheet'];
        }

        return in_array($format, ['csv', 'xml', 'xls', 'xlsx'], true) ? $format : 'unknown';
    }

    private static function options($export)
    {
        $options = $export->options;
        if (is_string($options)) {
            $options = @unserialize($options, ['allowed_classes' => false]);
        }
        return is_array($options) ? $options : [];
    }

    private static function postTypes(array $options)
    {
        $types = [];
        foreach ((array) ($options['cpt'] ?? []) as $type) {
            if (is_string($type) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $type)) {
                // Gravity Forms uses custom_<form id>; the form id is not a post type.
                $types[] = strpos($type, 'custom_') === 0 ? 'custom' : $type;
            }
        }
        return $types ? array_values(array_unique($types)) : ['unknown'];
    }
}
