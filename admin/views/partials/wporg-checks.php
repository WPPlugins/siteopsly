<?php
/**
 * Asks once before the first WordPress.org lookup (Dashboard and Plugins pages).
 * Shown until an admin chooses Turn on or No thanks; Settings has the same switch.
 */
if (!defined('ABSPATH')) exit;
if (SiteOpsly_Scanner::wporg_checks_chosen()) {
    return;
}
?>
<div class="siteopsly-card siteopsly-card--info siteopsly-wporg-ask">
    <p><strong>Check your plugins and themes on WordPress.org?</strong> SiteOpsly can show when each one was last updated, which WordPress version it is tested with, and its rating. It sends each one's slug (for example <code>contact-form-7</code>) to api.wordpress.org. You can change this later in Settings.</p>
    <p class="siteopsly-wporg-ask-actions">
        <button type="button" class="button button-primary siteopsly-wporg-on">Turn on</button>
        <button type="button" class="button siteopsly-wporg-no">No thanks</button>
    </p>
</div>
