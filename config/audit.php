<?php

return [

    'retention_months' => 24,

    'export_row_cap' => 50_000,

    'text_limit' => 500,

    /*
    | When one of these attributes changes, store the field name only.
    | Old values are "[redacted]" and new values are "[changed]".
    |
    */

    'redacted_attributes' => [
        'password',
        'remember_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'token',
        'secret_hash',
        'signing_key',
        'secret',
    ],

    /*
    | Lead notes and similar free text are recorded as changed, not copied.
    |
    */

    'omitted_text_attributes' => [
        'notes',
        'body',
        'note_template',
        'payload',
    ],

    'ignored_attributes' => [
        'created_at',
        'updated_at',
        'last_assigned_at',
        'last_used_at',
        'password_set_at',
        'email_normalized',
        'phone_digits',
    ],

];
