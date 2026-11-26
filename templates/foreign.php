<?php
/** Shown to a signed-in account that is not an active Studio Owner / Advisor (e.g. a WordPress admin). */
defined('ABSPATH') || exit;
?>
    <div class="card">
      <p><?php esc_html_e('You are signed in with an account that cannot use the Earning Portal.', 'vorwerk-earning-portal'); ?></p>
      <a class="button-primary ast-button" x-show="cfg.adminUrl" :href="cfg.adminUrl"><?php esc_html_e('Go to WordPress admin', 'vorwerk-earning-portal'); ?></a>
      <button class="button-primary" type="button" @click="logout"><?php esc_html_e('Sign out', 'vorwerk-earning-portal'); ?></button>
    </div>
