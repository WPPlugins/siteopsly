<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Plan cards for the SiteOpsly service (siteopsly-cloud: frontend/lib/plans-data.ts
 * + plan-copy.ts). Lists only what the service does: everything this plugin does
 * on the site itself works the same on every plan, connected or not.
 *
 * Optional: $siteopsly_current_plan (FREE|STARTER|PRO|AGENCY) highlights the
 * site's plan; $siteopsly_billing_url sends "Change plan" to Billing.
 */
if (!defined('ABSPATH')) exit;

$siteopsly_plans = [
    'FREE' => [
        'name' => 'Free', 'month' => 0, 'year' => 0,
        'sites' => '1 site',
        'items' => ['Uptime checks and email alerts', 'Vulnerability checks', 'Weekly offsite backup, kept 2 weeks (2 GB storage)'],
    ],
    'STARTER' => [
        'name' => 'Starter', 'month' => 9, 'year' => 90,
        'sites' => '3 sites included, up to 5 at $1/month each',
        'items' => ['Daily offsite backups, kept 7 days', 'Monthly client reports'],
    ],
    'PRO' => [
        'name' => 'Pro', 'month' => 29, 'year' => 290,
        'sites' => '20 sites included, up to 25 at $1/month each',
        'items' => ['Everything in Starter', 'Offsite backups kept 30 days', 'Client reports with your logo', 'API keys', 'Priority email support'],
    ],
    'AGENCY' => [
        'name' => 'Agency', 'month' => 69, 'year' => 690,
        'sites' => '50 sites included, more at $1/month each',
        'items' => ['Everything in Pro', 'Offsite backups kept 60 days', 'Best value for 50+ sites'],
    ],
];
$siteopsly_current = isset($siteopsly_current_plan) ? strtoupper((string) $siteopsly_current_plan) : '';
?>
<div class="siteopsly-plans">
    <?php foreach ($siteopsly_plans as $id => $p): ?>
        <div class="siteopsly-plan<?php echo $id === 'PRO' ? ' siteopsly-plan--popular' : ''; ?><?php echo $id === $siteopsly_current ? ' siteopsly-plan--current' : ''; ?>">
            <?php if ($id === $siteopsly_current): ?>
                <span class="siteopsly-plan__tag">Your plan</span>
            <?php elseif ($id === 'PRO'): ?>
                <span class="siteopsly-plan__tag siteopsly-plan__tag--popular">Most popular</span>
            <?php endif; ?>
            <h4 class="siteopsly-plan__name"><?php echo esc_html($p['name']); ?></h4>
            <p class="siteopsly-plan__price">$<?php echo esc_html($p['month']); ?><span>/month</span></p>
            <p class="siteopsly-plan__year"><?php echo $p['year'] ? esc_html('or $' . $p['year'] . '/year (2 months free)') : 'Free forever'; ?></p>
            <p class="siteopsly-plan__sites"><?php echo esc_html($p['sites']); ?></p>
            <ul class="siteopsly-plan__items">
                <?php foreach ($p['items'] as $item): ?>
                    <li><?php echo esc_html($item); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endforeach; ?>
</div>
<p class="siteopsly-plans__foot">
    Monthly or yearly, no contract. Change plans any time from Billing in the SiteOpsly dashboard.
    <a href="<?php echo esc_url(isset($siteopsly_billing_url) && $siteopsly_billing_url ? $siteopsly_billing_url : 'https://siteopsly.com/pricing'); ?>" target="_blank" rel="noopener"><?php echo isset($siteopsly_billing_url) && $siteopsly_billing_url ? 'Change plan' : 'Compare plans'; ?> &rarr;</a>
</p>
