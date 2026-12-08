<?php
defined('ABSPATH') || exit;

use Vorwerk\Portal\Admin\ConfigTransfer;
use Vorwerk\Portal\Admin\CsvExport;
use Vorwerk\Portal\Admin\DataReset;
use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\GithubUpdater;

$flash   = ConfigTransfer::take_flash();
$pending = (isset($_GET['step']) && $_GET['step'] === 'preview') ? ConfigTransfer::pending() : null;
$post    = admin_url('admin-post.php');
$labels  = [
    'new'     => ['New', 'active', 'Will be created as Draft (or with the file\'s status if you tick "Keep status").'],
    'replace' => ['Replace', 'locked', 'Not used yet: program fields are updated and its rules replaced.'],
    'skip'    => ['Skip', 'archived', 'Already has enrollments, sales or rewards on this site, so it is left unchanged.'],
];
?>
<div class="wrap">
  <h1 class="wp-heading-inline">Import / Export</h1>
  <hr class="wp-header-end">

  <?php if ($flash) : ?>
    <div class="<?php echo $flash['type'] === 'error' ? 'vw-errs' : 'vw-ok'; ?>">
      <?php foreach ($flash['lines'] as $line) : ?><div><?php echo esc_html($line); ?></div><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($pending) : ?>
    <div class="vw-card">
      <h2>Review the import</h2>
      <p>
        File from <strong><?php echo esc_html($pending['source_site'] ?: 'an unknown site'); ?></strong>
        <?php if ($pending['exported_at']) : ?>, exported <?php echo esc_html($pending['exported_at']); ?><?php endif; ?>
        <?php if ($pending['plugin_version']) : ?> (plugin <?php echo esc_html($pending['plugin_version']); ?>)<?php endif; ?>.
        Nothing has been written yet.
      </p>
      <table class="widefat striped">
        <thead><tr><th>Program</th><th>Name</th><th>Dates</th><th>Rules</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach (ConfigTransfer::plan($pending) as $item) :
            $c = $item['campaign'];
            [$label, $badge, $help] = $labels[$item['action']]; ?>
          <tr>
            <td><code><?php echo esc_html($c['campaign_code']); ?></code></td>
            <td><?php echo esc_html($c['campaign_name']); ?></td>
            <td><?php echo esc_html(substr($c['start_date'], 0, 10) . ' → ' . substr($c['end_date'], 0, 10)); ?></td>
            <td><?php echo (int) count($c['rules']); ?></td>
            <td><span class="vw-badge <?php echo esc_attr($badge); ?>"><?php echo esc_html($label); ?></span><br><small><?php echo esc_html($help); ?></small></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pending['campaigns']) : ?>
          <tr><td colspan="5">The file has no programs.</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <form method="post" action="<?php echo esc_url($post); ?>" style="margin-top:16px">
        <?php wp_nonce_field('vw_ep_import_confirm'); ?>
        <p><label><input type="checkbox" name="keep_status" value="1"> Keep status from the file (otherwise new programs are Draft and replaced programs keep this site's status)</label></p>
        <?php if ($pending['settings']) : ?>
          <p><label><input type="checkbox" name="settings" value="1" checked> Also import settings
            (<?php echo esc_html(implode(', ', array_map(static function ($k, $v) { return $k . ': ' . (is_array($v) ? 'email templates and recipients' : $v); }, array_keys($pending['settings']), $pending['settings']))); ?>)</label></p>
        <?php endif; ?>
        <p>
          <button type="submit" class="button button-primary" name="action" value="vw_ep_import_confirm">Import</button>
          <button type="submit" class="button" name="action" value="vw_ep_import_cancel">Cancel</button>
        </p>
      </form>
    </div>
  <?php else : ?>
    <div class="vw-card">
      <h2>Export configuration</h2>
      <p>Downloads programs, their reward rules and settings (serial number pattern, notification email templates and recipients) as a JSON file for another site. People, enrollments, sales, rewards and contract files are not included.</p>
      <form method="post" action="<?php echo esc_url($post); ?>">
        <?php wp_nonce_field('vw_ep_export'); ?>
        <input type="hidden" name="action" value="vw_ep_export">
        <?php foreach (Repository::campaigns() as $c) : ?>
          <p><label>
            <input type="checkbox" name="campaigns[]" value="<?php echo (int) $c['id']; ?>" checked>
            <code><?php echo esc_html($c['campaign_code']); ?></code> <?php echo esc_html($c['campaign_name']); ?>
            <span class="vw-badge <?php echo esc_attr($c['status']); ?>"><?php echo esc_html($c['status']); ?></span>
          </label></p>
        <?php endforeach; ?>
        <p><button type="submit" class="button button-primary">Download export</button></p>
      </form>
    </div>

    <div class="vw-card">
      <h2>Import configuration</h2>
      <p>Upload a file exported from this plugin (.json, up to 1 MB). You will see what changes before anything is saved.</p>
      <form method="post" action="<?php echo esc_url($post); ?>" enctype="multipart/form-data">
        <?php wp_nonce_field('vw_ep_import'); ?>
        <input type="hidden" name="action" value="vw_ep_import">
        <p><input type="file" name="config" accept=".json,application/json" required></p>
        <p><button type="submit" class="button">Upload and review</button></p>
      </form>
    </div>
  <?php endif; ?>

  <?php if (!$pending) : $counts = DataReset::counts(); ?>
    <div class="vw-card vw-danger">
      <h2>Clear Advisors and sales data</h2>
      <p>Deletes <strong>every Advisor</strong> with their WordPress login, all enrollments and contract files, all sales and invoice files, all rewards (including Studio Owner vouchers) and all notifications, in every program.
        <br>Kept: Studio Owners, Admins, Sale Admins, programs, reward rules and settings. The audit log is kept and records who cleared the data.</p>
      <table class="widefat striped vw-counts">
        <tbody>
          <?php foreach ([
              'advisors' => 'Advisors', 'enrollments' => 'Enrollments', 'contract_files' => 'Contract files', 'sales' => 'Sales (serial numbers)',
              'invoice_files' => 'Invoice files', 'rewards' => 'Rewards', 'notifications' => 'Notifications',
          ] as $key => $label) : ?>
            <tr><td><?php echo esc_html($label); ?></td><td><strong><?php echo (int) $counts[$key]; ?></strong></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <div class="vw-errs">
        <strong>This cannot be undone.</strong> Download the CSV exports first if you may need the data.
        <?php if ($counts['rewards_delivered']) : ?><br><?php echo (int) $counts['rewards_delivered']; ?> reward(s) were already handed over and will be deleted too.<?php endif; ?>
      </div>
      <div class="vw-export-row">
        <?php foreach (Repository::campaigns() as $c) : ?>
          <span><code><?php echo esc_html($c['campaign_code']); ?></code>
          <?php foreach (['enrollments' => 'Enrollments', 'sales' => 'Sales', 'rewards' => 'Rewards'] as $ds => $dsLabel) : ?>
            <form method="post" action="<?php echo esc_url($post); ?>" class="vw-export"><?php echo CsvExport::fields($ds); // phpcs:ignore WordPress.Security.EscapeOutput -- hidden fields built with esc_attr ?>
              <input type="hidden" name="campaign_id" value="<?php echo (int) $c['id']; ?>"><button class="button button-small"><?php echo esc_html($dsLabel); ?></button></form>
          <?php endforeach; ?></span><br>
        <?php endforeach; ?>
        <span><form method="post" action="<?php echo esc_url($post); ?>" class="vw-export"><?php echo CsvExport::fields('users'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
          <button class="button button-small">Users</button></form></span>
      </div>
      <form method="post" action="<?php echo esc_url($post); ?>" onsubmit="return confirm('Delete all Advisors and sales data? This cannot be undone.');">
        <?php wp_nonce_field(DataReset::ACTION); ?>
        <input type="hidden" name="action" value="<?php echo esc_attr(DataReset::ACTION); ?>">
        <p><label>Reason <small>(optional, saved in the audit log)</small><br><input type="text" name="reason" maxlength="255" class="regular-text"></label></p>
        <p><label>Type <code><?php echo esc_html(DataReset::CONFIRM); ?></code> to confirm<br>
          <input type="text" name="confirm" required pattern="<?php echo esc_attr(DataReset::CONFIRM); ?>" autocomplete="off" class="regular-text"></label></p>
        <p><button type="submit" class="button vw-button-danger">Delete all Advisors and sales data</button></p>
      </form>
    </div>
  <?php endif; ?>

  <div class="vw-card">
    <h2>Updates</h2>
    <p>
      Version <strong><?php echo esc_html(VW_EP_VERSION); ?></strong>. Updates come from GitHub Releases of
      <a href="<?php echo esc_url('https://github.com/' . GithubUpdater::repo()); ?>" target="_blank" rel="noopener"><?php echo esc_html(GithubUpdater::repo()); ?></a>
      and appear under Dashboard → Updates.
    </p>
    <?php if (current_user_can('update_plugins')) : ?>
      <p><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=vw_ep_check_update'), 'vw_ep_check_update')); ?>">Check for updates now</a></p>
    <?php endif; ?>
  </div>
</div>
