<?php
declare(strict_types=1);

use Pratyangi\Views\AuthHtml;
use Pratyangi\Views\View;

/** @var bool $fromCheckout ?next=/checkout was given */
/** @var string $query "" or "?next=/checkout" */
// SignupView.tsx
$smsEnabled = $smsEnabled ?? true;
$lead = $fromCheckout ? 'Create an account to check out. Bag saved.' : 'Create an account to track orders and save addresses.';
?><h1 class="neurva_title">Create your account</h1><p class="neurva_lead"><?= View::e($lead) ?></p><?= ($googleClientId ?? null) !== null ? AuthHtml::google($googleClientId, true) : '' ?><?= $smsEnabled ? AuthHtml::modeTabs() : '' ?><form class="neurva_form" novalidate id="pf-panel-email" role="tabpanel" aria-labelledby="pf-mode-email" data-pf="auth-form" data-pf-panel="email"><div class="pf_hp" aria-hidden="true"><label for="pf-hp-website">Website (leave empty)</label><input id="pf-hp-website" name="website" type="text" tabindex="-1" autocomplete="off" value=""/></div><?= AuthHtml::textField('auth-name', 'Full name', ['placeholder' => 'Your full name', 'autocomplete' => 'name']) ?><?= AuthHtml::textField('auth-email', 'Email address', ['type' => 'email', 'placeholder' => 'you@example.com', 'autocomplete' => 'email', 'inputmode' => 'email']) ?><?= AuthHtml::mobileField('auth-mobile') /* SF19 */ ?><div><?= AuthHtml::passwordField('auth-password', 'Password', 'Create a password', 'new-password') ?><?= AuthHtml::passwordStrength() ?></div><?= AuthHtml::passwordField('auth-confirm', 'Confirm password', 'Re-enter your password', 'new-password') ?><?= AuthHtml::consent('auth') ?><div data-pf="auth-offers"><label class="neurva_check"><input type="checkbox" id="auth-offers"/><span class="neurva_box" aria-hidden="true"></span><span>Send me offers and new arrivals by SMS, WhatsApp and email.</span></label></div><button type="submit" class="neurva_submit">Create Account</button></form><?= $smsEnabled ? AuthHtml::otpForm(true) : '' ?><p class="neurva_switch">Already have an account? <a href="/login<?= View::e($query) ?>">Sign in</a></p>
