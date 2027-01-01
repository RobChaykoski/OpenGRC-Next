<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are used during authentication for various
    | messages that we need to display to the user. You are free to modify
    | these language lines according to your application's requirements.
    |
    */

    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',

    'two_factor' => [
        'required_title' => 'Two-factor authentication is required for administrators',
        'required_body' => 'Your administrator account must enrol two-factor authentication before you can use OpenGRC. Enrol below, then reload the page.',
        'step_up_title' => 'Verify your sign-in',
        'step_up_body' => 'A 6-digit verification code was sent to your SWOCTS notifications. Enter it below, or use your authenticator app or a recovery code.',
        'step_up_send_failed' => 'We could not send a notification code. Use your authenticator app or a recovery code to continue.',
        'code_label' => 'Verification code',
        'code_placeholder' => '000000',
        'send_new_code' => 'Send a new code',
        'use_code' => 'Use verification code',
        'code_sent_title' => 'Code sent',
        'code_sent_body' => 'Check your SWOCTS notifications for the new verification code.',
        'code_failed_title' => 'Code not sent',
        'code_failed_body' => 'The notification could not be sent. You can retry or use your authenticator app or a recovery code.',
        'resend_wait' => 'Please wait :seconds seconds before requesting another code.',
    ],

];
