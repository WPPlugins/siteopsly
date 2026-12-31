<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * How to connect, in the order that actually works: add the site in the app,
 * then paste its key here. Uses #connection-key-input / #connect-site-btn
 * (assets/js/admin.js, initSettingsPage).
 */
if (!defined('ABSPATH')) exit;
?>
<ol class="siteopsly-steps">
    <li>
        <h3>Add this site in SiteOpsly</h3>
        <p>Sign in (or create a free account), open <strong>Sites</strong> and click <strong>Add site</strong>. Use this address:</p>
        <p><code><?php echo esc_html(home_url()); ?></code></p>
        <p><a class="button" href="<?php echo esc_url(SiteOpsly_Cloud_Sync::get_instance()->get_dashboard_url() . '/dashboard/sites'); ?>" target="_blank" rel="noopener">Open SiteOpsly &rarr;</a></p>
    </li>
    <li>
        <h3>Paste the key it gives you</h3>
        <p>SiteOpsly shows a key once the site is added. You can find it again under <strong>Keys &amp; API</strong>.</p>
        <div class="siteopsly-key-row">
            <label class="screen-reader-text" for="connection-key-input">Connection key</label>
            <input type="text" id="connection-key-input" class="regular-text" placeholder="Paste your key" autocomplete="off" spellcheck="false">
            <button type="button" class="button button-primary" id="connect-site-btn">Connect</button>
        </div>
        <p class="siteopsly-muted">By connecting, you agree to the SiteOpsly <a href="https://siteopsly.com/terms" target="_blank" rel="noopener">Terms of Service</a> and <a href="https://siteopsly.com/privacy" target="_blank" rel="noopener">Privacy Policy</a>. From then on this site sends SiteOpsly its details (address, WordPress and PHP versions, plugins and themes), security events (failed logins, changed files, PHP errors) and its backups; the plugin's readme lists every item. Disconnect any time to stop.</p>
        <div id="connection-result" class="siteopsly-result"></div>
    </li>
</ol>
<p class="siteopsly-muted">Stuck? <a href="<?php echo esc_url(siteopsly_docs_url('getting-started')); ?>" target="_blank" rel="noopener">Read the setup guide</a> or email <a href="mailto:hello@siteopsly.com">hello@siteopsly.com</a>.</p>
