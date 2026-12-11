<?php

use Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\Client;
use Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\ErrorInfo;
use Wpae\Telemetry\ErrorText;
use Wpae\Telemetry\ExportProperties;

class PMXE_Telemetry {

    const PRODUCT = 'wpae';
    const RUNS_OPTION = 'wpai_telemetry_runs_wpae';

    private static $instance;
    private $client;
    private $active_run;
    private $request_trigger;

    public static function boot() {
        try {
            if (self::$instance || !class_exists(Client::class)) {
                return;
            }
            self::$instance = new self();
        } catch (\Throwable $e) {
        }
    }

    private function __construct() {
        $this->client = Client::boot(array(
            'product' => self::PRODUCT,
            'edition' => 'free',
            'plugin_version' => PMXE_VERSION,
            'version_options' => array('wp_all_export_free_db_version', 'wp_all_export_db_version'),
            'plugin_file' => PMXE_Plugin::FILE,
        ));
        $this->hook('init', 'register_backfill', 30);
        $this->hook('wpai_telemetry_daily_wpae', 'inventory');
        $this->hook('pmxe_before_export', 'started');
        $this->hook('pmxe_after_export', 'completed', 10, 2);
        $this->hook('admin_notices', 'notice');
        $this->hook('admin_post_pmxe_telemetry', 'save_consent');
        $this->hook('admin_footer', 'links');
        $this->hook('wp_ajax_wpallexport', 'watch_ajax', 0);
        $this->hook('pmxe_scheduled_request_authenticated', 'scheduling_request');
    }

    private function hook($hook, $method, $priority = 10, $args = 1) {
        add_action($hook, function () use ($method) {
            $this->attempt($method, func_get_args());
        }, $priority, $args);
    }

    private function attempt($method, $args = array()) {
        try {
            return call_user_func_array(array($this, $method), $args);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function wizard_step($action, $isWizard = true, $export = null, array $options = array()) {
        if (self::$instance) {
            self::$instance->attempt('track_wizard_step', array($action, $isWizard, $export, $options));
        }
    }

    private function track_wizard_step($action, $isWizard, $export, array $options) {
        if ($this->client->isEnabled()) {
            \Wpae\Telemetry\Wizard::viewed($this->client, $action, $isWizard, $export, $options);
        }
    }

    public static function addon_required($addon, array $options, $export = null) {
        if (self::$instance) {
            self::$instance->attempt('track_addon_refusal', array($addon, $options, $export));
        }
    }

    private function track_addon_refusal($addon, array $options, $export) {
        if ($this->client->isEnabled()) {
            \Wpae\Telemetry\Wizard::refused($this->client, $addon, $options, $export, $this->trigger($export));
            if ($export) {
                $runs = (array) get_option(self::RUNS_OPTION, array());
                $runs[(int) $export->id] = array('number' => (int) $export->iteration + 1, 'ended' => true);
                update_option(self::RUNS_OPTION, $runs, false);
                $this->active_run = null;
            }
        }
    }

    public static function created($record) {
        if (self::$instance) {
            self::$instance->attempt('track_created', array($record));
        }
    }

    public static function deleted($id) {
        if (self::$instance) {
            self::$instance->attempt('delete_run', array((int) $id));
        }
    }

    private function delete_run($id) {
        $runs = (array) get_option(self::RUNS_OPTION, array());
        unset($runs[$id]);
        if ($runs) {
            update_option(self::RUNS_OPTION, $runs, false);
        } else {
            delete_option(self::RUNS_OPTION);
        }
        if ($this->active_run === $id) {
            $this->active_run = null;
        }
    }

    public static function settings() {
        if (self::$instance && current_user_can('manage_options')) {
            require PMXE_Plugin::ROOT_DIR . '/views/admin/settings/telemetry.php';
        }
    }

    public static function watch_run($id) {
        if (self::$instance) {
            self::$instance->attempt('watch', array((int) $id));
        }
    }

    public static function failed_run($id, $error = 'The export could not finish.', $category = 'export_error') {
        if (self::$instance) {
            self::$instance->attempt('failed', array((int) $id, $error, $category));
        }
    }

    private function own_screen() {
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen selection; consent writes verify their own nonce.
        return strpos($page, 'pmxe-admin-') === 0;
    }

    private function save_consent() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change usage tracking.', 'wp-all-export'), '', array('response' => 403));
        }
        check_admin_referer('pmxe-telemetry');
        $source = isset($_POST['source']) && $_POST['source'] === 'notice' ? 'notice' : 'settings';
        $allowed = isset($_POST['allowed']) && $_POST['allowed'] === '1';
        $this->client->setOptIn($allowed, $source);
        if (!$allowed) {
            delete_option(self::RUNS_OPTION);
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=pmxe-admin-settings'));
        exit;
    }

    private function notice() {
        if ($this->own_screen() && current_user_can('manage_options') && $this->client->shouldShowNotice()) {
            require PMXE_Plugin::ROOT_DIR . '/views/admin/telemetry-notice.php';
        }
    }

    private function links() {
        if (!$this->own_screen() || !$this->client->isEnabled()) {
            return;
        }
        $config = $this->client->linkArgs();
        $config['wpai_loc'] = 'wpae_admin';
        require PMXE_Plugin::ROOT_DIR . '/views/admin/telemetry-links.php';
    }

    private function trigger($record = null) {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        if (in_array($this->request_trigger, array('cron', 'scheduling'), true)) {
            return $this->request_trigger;
        }
        $action = isset($_GET['action']) && is_string($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Classifies an existing run; never authorizes consent or starts a run.
        $cron = ($record && !empty($record->triggered)) || (function_exists('wp_doing_cron') && wp_doing_cron()) || in_array($action, array('processing', 'trigger'), true);
        if ($cron) {
            return 'cron';
        }
        return 'manual';
    }

    private function scheduling_request() {
        // The authenticated hook also fires for ordinary cron-key URLs. Only
        // the service worker (tasks/makerequest.py) sends this exact user agent.
        $this->request_trigger = (isset($_SERVER['HTTP_USER_AGENT']) && wp_unslash($_SERVER['HTTP_USER_AGENT']) === 'WPAI Scheduler') ? 'scheduling' : 'cron'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison only; never emitted and never used for authorization.
    }

    /** Automatic Scheduling names each run it starts; repeating the name lets its report and ours count as one run. */
    private function schedule_run($record) {
        $id = isset($_SERVER['HTTP_X_WPAI_SCHEDULE_RUN_ID']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WPAI_SCHEDULE_RUN_ID']))) : '';

        return $this->trigger($record) === 'scheduling' && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id)
            ? array('schedule_run_id' => $id) : array();
    }

    private function started($id) {
        if (!$this->client->isEnabled()) {
            return;
        }
        $record = $this->record($id);
        $runs = (array) get_option(self::RUNS_OPTION, array());
        $number = (int) $record->iteration + 1;
        if (empty($runs[(int) $id]['started']) || !empty($runs[(int) $id]['ended']) || ($runs[(int) $id]['number'] ?? 0) !== $number) {
            $runs[(int) $id] = array('started' => time(), 'trigger' => $this->trigger($record), 'number' => $number, 'ended' => false) + $this->schedule_run($record);
        }
        update_option(self::RUNS_OPTION, $runs, false);
        $this->watch($id);
    }

    private function watch_ajax() {
        if (current_user_can(PMXE_Plugin::$capabilities) && check_ajax_referer('wp_all_export_secure', 'security', false)) {
            $id = isset($_REQUEST['id']) ? absint($_REQUEST['id']) : 0;
            if (!$id && PMXE_Plugin::$session) {
                $id = (int) PMXE_Plugin::$session->update_previous;
            }
            $this->watch($id);
        }
    }

    private function watch($id) {
        if (!$id || !$this->client->isEnabled()) {
            return;
        }
        $this->active_run = (int) $id;
        static $registered = false;
        if (!$registered) {
            $registered = true;
            // Core's earlier fatal handler can terminate before our shutdown callback.
            add_filter('wp_php_error_message', function ($message, $error) {
                $this->attempt('fatal', array($error));
                return $message;
            }, 1, 2);
            register_shutdown_function(function () {
                $this->attempt('fatal', array(error_get_last()));
            });
        }
    }

    private function fatal($error) {
        if ($this->active_run && is_array($error) && isset($error['type'], $error['message'])
            && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) {
            $this->failed($this->active_run, new \ErrorException($error['message'], 0, $error['type'], $error['file'] ?? '', $error['line'] ?? 0), 'php_fatal');
        }
    }

    private function record($id) {
        $record = new PMXE_Export_Record();
        $record->getById((int) $id);
        return $record;
    }

    private function track_created($record) {
        if ($this->client->isEnabled() && empty($record->parent_id)) {
            $this->client->track('export_created', ExportProperties::base($record) + array('created_via' => 'wizard'), array(), null, 'pmxe_created:' . $record->id);
        }
    }

    private function completed($id, $record) {
        $this->active_run = null;
        if (!empty($record->canceled) || !empty($record->parent_id)) {
            return;
        }
        if (!$this->client->isEnabled()) {
            return;
        }
        $runs = (array) get_option(self::RUNS_OPTION, array());
        $run = $runs[(int) $id] ?? array();
        if (!empty($run['ended']) && ($run['number'] ?? 0) === (int) $record->iteration) {
            return;
        }
        $props = ExportProperties::completed($record, $run['trigger'] ?? $this->trigger($record), isset($run['started']) ? time() - $run['started'] : null)
            + array_intersect_key($run, array('schedule_run_id' => true));
        $this->client->track('export_run_completed', $props, array(), null, $this->run_seed($record));
        $runs[(int) $id] = array('number' => (int) $record->iteration, 'ended' => true);
        update_option(self::RUNS_OPTION, $runs, false);
    }

    private function failed($id, $error = 'The export could not finish.', $category = 'export_error') {
        $this->active_run = null;
        if (!$this->client->isEnabled()) {
            return;
        }
        $record = $this->record($id);
        if ($record->isEmpty()) {
            return;
        }
        if ($error instanceof \Throwable && $category !== 'php_fatal') {
            $category = 'exception';
        }
        $failure = ErrorInfo::from($error, PMXE_Plugin::ROOT_DIR, $category);
        $failure['private']['error_raw'] = ErrorText::scrub($failure['private']['error_raw'], PMXE_Plugin::ROOT_DIR);
        if (!$error instanceof \Throwable) {
            $failure['properties']['error_observed_at'] = $failure['properties']['error_location'];
            unset($failure['properties']['error_location']);
        }
        $runs = (array) get_option(self::RUNS_OPTION, array());
        if (!empty($runs[(int) $id]['ended']) && ($runs[(int) $id]['number'] ?? 0) === (int) $record->iteration + 1) {
            return;
        }
        $this->client->track('export_run_failed', array('export_id' => (int) $id, 'trigger' => $runs[(int) $id]['trigger'] ?? $this->trigger($record)) + array_intersect_key($runs[(int) $id] ?? array(), array('schedule_run_id' => true)) + $failure['properties'], $failure['private'], null, 'export_run:' . $id . ':' . ((int) $record->iteration + 1) . ':failed');
        $runs[(int) $id] = array('number' => (int) $record->iteration + 1, 'ended' => true);
        update_option(self::RUNS_OPTION, $runs, false);
    }

    private function inventory() {
        if (!$this->client->isEnabled()) {
            return;
        }
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id, options, scheduled FROM {$wpdb->prefix}pmxe_exports WHERE parent_id = 0"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current inventory from plugin-owned tables; cached counts would become stale after runs or edits.
        $this->client->track('inventory_reported', ExportProperties::inventory($rows));
    }

    private function register_backfill() {
        $this->client->backfillOnce('history_v1', function ($backfill) {
            global $wpdb;
            $after = 0;
            do {
                // WPAE retains only the latest run per export, not a run-history table.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT id, options, scheduled, exported, registered_on, iteration FROM {$wpdb->prefix}pmxe_exports WHERE id > %d AND iteration > 0 AND parent_id = 0 AND processing = 0 AND executing = 0 AND triggered = 0 AND canceled = 0 ORDER BY id ASC LIMIT 100", $after)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh run history from plugin-owned tables with prepared values; caching could miss completed runs.
                foreach ($rows as $row) {
                    $after = (int) $row->id;
                    $timestamp = get_gmt_from_date($row->registered_on, 'U');
                    if (!$timestamp || $timestamp < 1) {
                        continue;
                    }
                    $row->options = maybe_unserialize($row->options);
                    if (!$backfill->add('export_run_completed', ExportProperties::completed($row, null, null), (int) $timestamp, $this->run_seed($row))) {
                        return false;
                    }
                }
            } while (count($rows) === 100);
            return !$wpdb->last_error;
        });
    }

    private function run_seed($record) {
        return 'pmxe_exports:' . (int) $record->id . ':' . (int) $record->iteration;
    }
}
