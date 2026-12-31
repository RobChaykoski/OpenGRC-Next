<?php

return [
    '401' => [
        'title' => 'Sign-in required',
        'fallback' => 'You need to sign in to continue.',
        'help' => 'Sign in with your OpenGRC account or Authentik SSO. If you are already signed in as another account, sign out first and try again.',
        'action' => 'Go to sign in',
    ],
    '403' => [
        'title' => 'Access denied',
        'fallback' => 'You do not have permission to access this page.',
        'help' => 'If you believe you should have access, ask an administrator to check your role, group membership or client scope. Include this page and the time it happened.',
    ],
];
