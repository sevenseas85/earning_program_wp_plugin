<?php
/** Sign-in cards (email + password, then 6-digit code) and "forgot password". Rendered by [vorwerk_login] for guests. */
defined('ABSPATH') || exit;
?>
<div class="vw-login">
        <!-- step 1 -->
        <div class="card" x-show="step==='login'">
          <h2><?php esc_html_e('Sign in', 'vorwerk-earning-portal'); ?></h2>
          <p class="muted"><?php esc_html_e('Enter your email and password. We’ll then email you a 6-digit code.', 'vorwerk-earning-portal'); ?></p>
          <form class="stack" @submit.prevent="submitLogin">
            <label class="field"><?php esc_html_e('Email or username', 'vorwerk-earning-portal'); ?>
              <input class="input" type="text" x-model="form.identifier" autocomplete="username" required>
            </label>
            <label class="field"><?php esc_html_e('Password', 'vorwerk-earning-portal'); ?>
              <input class="input" type="password" x-model="form.password" autocomplete="current-password" required>
            </label>
            <div class="form-foot"><button class="link-button" type="button" @click="openForgot"><?php esc_html_e('Forgot password?', 'vorwerk-earning-portal'); ?></button></div>
            <p class="msg-error" x-show="error" x-text="error" role="alert"></p>
            <button class="button-primary button-wide" type="submit" :disabled="busy"><span x-text="busy ? t('please_wait') : t('continue')"></span></button>
          </form>
        </div>

        <!-- step 2 -->
        <div class="card" x-show="step==='otp'">
          <h2><?php esc_html_e('Check your email', 'vorwerk-earning-portal'); ?></h2>
          <p class="muted"><?php esc_html_e('We sent a 6-digit code to', 'vorwerk-earning-portal'); ?> <strong x-text="emailHint"></strong>.</p>
          <form class="stack" @submit.prevent="submitOtp">
            <input class="input input-otp" x-ref="otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required
                   x-model="otp" @input="otp = otp.replace(/\D/g,'')" placeholder="000000" aria-label="<?php esc_attr_e('6-digit code', 'vorwerk-earning-portal'); ?>">
            <p class="muted"><?php esc_html_e('Code expires in', 'vorwerk-earning-portal'); ?> <strong x-text="mmss(expiresLeft)"></strong></p>
            <p class="msg-error" x-show="error" x-text="error" role="alert"></p>
            <p class="msg-ok" x-show="info && !error" x-text="info"></p>
            <button class="button-primary button-wide" type="submit" :disabled="busy || otp.length!==6 || expiresLeft<=0"><?php esc_html_e('Verify & sign in', 'vorwerk-earning-portal'); ?></button>
            <div class="form-foot">
              <button class="link-button" type="button" @click="resend" :disabled="busy || resendLeft>0"><span x-text="resendLeft>0 ? t('resend_in', resendLeft) : t('resend')"></span></button>
              <button class="link-button" type="button" @click="backToLogin"><?php esc_html_e('Back', 'vorwerk-earning-portal'); ?></button>
            </div>
          </form>
        </div>

        <!-- forgot password, step 1 -->
        <div class="card" x-show="step==='forgot'">
          <h2><?php esc_html_e('Reset password', 'vorwerk-earning-portal'); ?></h2>
          <p class="muted"><?php esc_html_e('Enter your email or username. We’ll email you a 6-digit code.', 'vorwerk-earning-portal'); ?></p>
          <form class="stack" @submit.prevent="submitForgot">
            <label class="field"><?php esc_html_e('Email or username', 'vorwerk-earning-portal'); ?>
              <input class="input" x-ref="forgot" type="text" x-model="form.identifier" autocomplete="username" required>
            </label>
            <p class="msg-error" x-show="error" x-text="error" role="alert"></p>
            <button class="button-primary button-wide" type="submit" :disabled="busy"><span x-text="busy ? t('please_wait') : t('send_code')"></span></button>
            <div class="form-foot">
              <button class="link-button" type="button" @click="backToLogin"><?php esc_html_e('Back', 'vorwerk-earning-portal'); ?></button>
            </div>
          </form>
        </div>

        <!-- forgot password, step 2 -->
        <div class="card" x-show="step==='reset'">
          <h2><?php esc_html_e('Reset password', 'vorwerk-earning-portal'); ?></h2>
          <p class="muted"><?php esc_html_e('If the account exists, we have emailed it a 6-digit code.', 'vorwerk-earning-portal'); ?></p>
          <form class="stack" @submit.prevent="submitReset">
            <input class="input input-otp" x-ref="resetCode" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required
                   x-model="reset.code" @input="reset.code = reset.code.replace(/\D/g,'')" placeholder="000000" aria-label="<?php esc_attr_e('6-digit code', 'vorwerk-earning-portal'); ?>">
            <p class="muted"><?php esc_html_e('Code expires in', 'vorwerk-earning-portal'); ?> <strong x-text="mmss(expiresLeft)"></strong></p>
            <label class="field"><?php esc_html_e('New password', 'vorwerk-earning-portal'); ?>
              <input class="input" type="password" x-model="reset.next" autocomplete="new-password" minlength="8" required>
            </label>
            <label class="field"><?php esc_html_e('Confirm new password', 'vorwerk-earning-portal'); ?>
              <input class="input" type="password" x-model="reset.confirm" autocomplete="new-password" minlength="8" required>
            </label>
            <p class="msg-error" x-show="error" x-text="error" role="alert"></p>
            <p class="msg-ok" x-show="info && !error" x-text="info"></p>
            <button class="button-primary button-wide" type="submit" :disabled="busy || reset.code.length!==6 || expiresLeft<=0"><?php esc_html_e('Save & sign in', 'vorwerk-earning-portal'); ?></button>
            <div class="form-foot">
              <button class="link-button" type="button" @click="resendReset" :disabled="busy || resendLeft>0"><span x-text="resendLeft>0 ? t('resend_in', resendLeft) : t('resend')"></span></button>
              <button class="link-button" type="button" @click="backToLogin"><?php esc_html_e('Back', 'vorwerk-earning-portal'); ?></button>
            </div>
          </form>
        </div>
</div>
