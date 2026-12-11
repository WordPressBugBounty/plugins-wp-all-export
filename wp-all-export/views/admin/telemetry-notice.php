<?php
if (!defined('ABSPATH')) exit;
?>
<div class="notice notice-info">
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('pmxe-telemetry'); ?>
        <input type="hidden" name="action" value="pmxe_telemetry" />
        <input type="hidden" name="source" value="notice" />
        <h3><?php esc_html_e('Help make WP All Export better', 'wp-all-export'); ?></h3>
        <p><?php esc_html_e('Share how you use WP All Import and WP All Export, and we\'ll know which features, add-ons and import types to improve first. You can change this anytime in Settings.', 'wp-all-export'); ?></p>
        <p>
            <button type="submit" class="button button-primary" name="allowed" value="1"><?php esc_html_e('Allow', 'wp-all-export'); ?></button>
            <button type="submit" class="button button-link" name="allowed" value="0"><?php esc_html_e('No thanks', 'wp-all-export'); ?></button>
        </p>
    </form>
</div>
