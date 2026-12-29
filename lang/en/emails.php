<?php

// ══════════════════════════════════════════════════════════════════
//  Vero Clinics — Email Strings (English)
//
//  Every key here is referenced from resources/views/emails/*.blade.php
//  or from app/Notifications/*.php. A missing key is not a silent
//  failure — Laravel renders the raw key ("emails.verify_code.heading")
//  straight into the delivered email, so keep this file in sync with
//  lang/ar/emails.php key-for-key.
// ══════════════════════════════════════════════════════════════════

return [

    // ── Email verification code ───────────────────────────────────
    'verify_code' => [
        'subject'     => 'Your Vero Clinics verification code',
        'heading'     => 'Confirm your email address',
        'greeting'    => 'Hi :name,',
        'intro'       => 'Use the code below to finish setting up your Vero Clinics account.',
        'expire'      => 'This code expires in :count minutes.',
        'instruction' => 'Enter it on the verification screen to activate your account.',
        'ignore'      => "If you didn't create this account, you can safely ignore this email.",
        'closing'     => 'Welcome aboard.',
    ],

    // ── Password reset ────────────────────────────────────────────
    'reset_password' => [
        'subject'  => 'Reset your Vero Clinics password',
        'heading'  => 'Reset your password',
        'greeting' => 'Hi :name,',
        'intro'    => 'We received a request to reset the password for your Vero Clinics account.',
        'button'   => 'Reset password',
        'expire'   => 'This link expires in :count minutes.',
        'fallback' => "If the button doesn't work, copy and paste this link into your browser:",
        'ignore'   => 'If you did not request a password reset, no action is needed — your password stays unchanged.',
        'closing'  => 'Thanks.',
    ],

    // ── Invitation to join a clinic ───────────────────────────────
    'invitation' => [
        'subject'  => 'You have been invited to :clinic on Vero Clinics',
        'heading'  => 'Join :clinic',
        'greeting' => 'Hi :name,',
        'intro'    => 'You have been added to :clinic as :role. Choose your password to start using your account.',
        'button'   => 'Choose my password',
        'expire'   => 'This link expires in :count minutes. If it has expired, ask your clinic owner to send a new invitation.',
        'fallback' => 'If the button does not work, copy this link into your browser:',
        'ignore'   => "If you weren't expecting this invitation, you can safely ignore this email.",
        'closing'  => 'Welcome aboard.',
    ],

    // ── Subscription ending ───────────────────────────────────────
    'subscription_ending' => [
        'subject'       => '{0} Your Vero Clinics subscription ends today|{1} Your Vero Clinics subscription ends tomorrow|[2,*] Your Vero Clinics subscription ends in :days days',
        'heading'       => 'Your subscription is ending soon',
        'greeting'      => 'Hi :name,',
        'intro'         => '{0} The subscription for :company ends today.|{1} The subscription for :company ends tomorrow.|[2,*] The subscription for :company ends in :days days.',
        'ends_on_label' => 'Last day you can sign in',
        'what_happens'  => 'After that date nobody on your team will be able to sign in, but none of your records are deleted — everything is waiting for you the moment the subscription is renewed.',
        'how_to_renew'  => 'To keep working without a break, contact us before that date to renew.',
        'closing'       => 'Thank you for using Vero Clinics.',
    ],

    // ── Shared layout ─────────────────────────────────────────────
    'footer_tagline' => 'Bookkeeping, kept simple.',

];
