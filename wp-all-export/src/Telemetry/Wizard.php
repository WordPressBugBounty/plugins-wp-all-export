<?php

namespace Wpae\Telemetry;

use Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\ErrorInfo;

/** Per-user funnel state is separate from options that can become an export. */
final class Wizard
{

    public static function refused($client, $addon, array $options, $export = null, $trigger = 'manual')
    {
        if (!in_array($addon, ['user', 'woocommerce', 'acf', 'gravity_forms'], true)) {
            return;
        }
        $admin = is_admin() && get_current_user_id();
        $key = $admin ? 'wpai_telemetry_wizard_wpae_' . get_current_user_id()
            : 'wpai_telemetry_refusal_wpae_' . (int) ($export->id ?? 0) . '_' . (int) ($export->iteration ?? 0);
        $state = get_transient($key);
        if (!is_array($state)) {
            $state = ['id' => bin2hex(random_bytes(16)), 'context' => 'new', 'seen' => []];
            if (!set_transient($key, $state, 7200)) {
                return;
            }
        }
        $properties = array_intersect_key(ExportProperties::wizard($export, $options), array_flip(['export_id', 'post_type', 'export_format']));
        $refusal = $addon . ':' . ($properties['post_type'] ?? 'unknown');
        if (!empty($state['refused'][$refusal])) {
            return;
        }
        $failure = ErrorInfo::from('A required export add-on is inactive.', \PMXE_Plugin::ROOT_DIR, 'addon_required', 'addon_unavailable');
        $failure['properties']['error_observed_at'] = $failure['properties']['error_location'];
        unset($failure['properties']['error_location']);
        if ($client->track('export_run_failed', $properties + [
            'trigger' => $trigger, 'addon' => $addon,
        ] + $failure['properties'], $failure['private'], null, 'wizard:' . $state['id'] . ':refused:' . $refusal)) {
            $state['refused'][$refusal] = true;
            $state['seen']['refusal'] = true;
            set_transient($key, $state, 7200);
        }
    }

    public static function viewed($client, $action, $isWizard, $export, array $options)
    {
        $steps = ['index' => ['select', 1], 'template' => ['template', 2], 'options' => ['options', 3], 'process' => ['process', 4]];
        if (!isset($steps[$action]) || sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET'
            || !is_admin() || !get_current_user_id() || wp_doing_ajax() || \PMXE_Plugin::is_ajax()
            || strpos(sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'] ?? '')), 'json') !== false || isset($_GET['preview'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only preview guard; never changes consent.
            return;
        }

        list($step, $number) = $steps[$action];
        $key = 'wpai_telemetry_wizard_wpae_' . get_current_user_id();
        $state = get_transient($key);
        $editContext = 'edit:' . (int) ($export->id ?? 0);
        // Editing a real-time export can redirect to the new-export process controller.
        $continuingEdit = $action === 'process' && is_array($state) && $state['context'] === $editContext;
        $wizard = !$isWizard || $continuingEdit ? 'edit' : 'new';
        $context = $wizard === 'edit' ? $editContext : 'new';
        // A bare New Export menu load clears the plugin session. Back uses action=index.
        // Keep the ID on a reload of that initial bare page, too.
        $navigationAction = isset($_GET['action']) && is_string($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation selects per-user funnel state; consent is separately nonce-protected.
        $fresh = $action === 'index' && $navigationAction !== 'index'
            && is_array($state) && !empty(array_diff(array_keys($state['seen']), ['select']));
        $newSession = !is_array($state) || $state['context'] !== $context || $fresh;
        if ($newSession) {
            $state = ['id' => bin2hex(random_bytes(16)), 'context' => $context, 'seen' => []];
        }
        if (!empty($state['seen'][$step])) {
            return;
        }

        // Persist a new ID before queueing. Unchanged transients can return false.
        // A stable UUID also deduplicates concurrent views of an existing session.
        if ($newSession && !set_transient($key, $state, 7200)) {
            return;
        }
        $properties = [
            'step' => $step,
            'step_number' => $number,
            'wizard' => $wizard,
            'wizard_id' => $state['id'],
        ] + ExportProperties::wizard($export, $options);
        if ($client->track('export_wizard_step_viewed', $properties, [], null, 'wizard:' . $state['id'] . ':' . $step)) {
            $state['seen'][$step] = true;
            set_transient($key, $state, 7200);
        }
    }
}
