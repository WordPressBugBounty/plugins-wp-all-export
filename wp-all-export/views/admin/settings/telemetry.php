<?php
if (!defined('ABSPATH')) exit;
if (\Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\Environment::isHostedDemo()) return;
?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="settings">
    <?php wp_nonce_field('pmxe-telemetry'); ?>
    <input type="hidden" name="action" value="pmxe_telemetry" />
    <input type="hidden" name="source" value="settings" />
    <h3><?php esc_html_e('Usage Tracking', 'wp-all-export'); ?></h3>
    <p><label for="pmxe-allow-usage-tracking"><input id="pmxe-allow-usage-tracking" name="allowed" type="checkbox" value="1" aria-describedby="pmxe-usage-description" <?php checked(\Soflyy\WpAllExport\Vendor\Soflyy\WpaiTelemetry\Client::get('wpae')->isAllowed()); ?> /> <?php esc_html_e('Allow Usage Tracking', 'wp-all-export'); ?></label></p>
    <p id="pmxe-usage-description" class="description"><?php esc_html_e('By allowing us to track usage data, we\'ll know which features, add-ons and import types to improve first.', 'wp-all-export'); ?> <?php esc_html_e('This setting applies to WP All Import and WP All Export.', 'wp-all-export'); ?></p>
    <p class="submit-buttons"><button type="submit" class="button button-primary"><?php esc_html_e('Save Settings', 'wp-all-export'); ?></button></p>
</form>
