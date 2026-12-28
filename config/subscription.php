<?php

return [

    /*
    |--------------------------------------------------------------------------
    | How a subscription works
    |--------------------------------------------------------------------------
    |
    | There are no plans. For every organization the Super Admin sets:
    |   · the number of users it has bought,
    |   · the price of one user per month (the monthly total is users × price),
    |   · the date its subscription ends,
    |   · and which modules it gets (the module switches).
    | Those four values live on the organization itself (companies table).
    | After the end date nobody in the organization can sign in; the Super
    | Admin renews it by entering a new end date. Renewal is done by a person —
    | there is deliberately no online payment in this phase.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Advance warning
    |--------------------------------------------------------------------------
    |
    | How many days before the end date the Organization Admin is emailed,
    | and how many days out the in-app banner starts showing. A week, so the
    | customer is told well before they lose access rather than on the
    | morning it happens.
    |
    */
    'notify_days_before' => (int) env('SUBSCRIPTION_NOTIFY_DAYS_BEFORE', 7),

    /*
    |--------------------------------------------------------------------------
    | Re-notification interval
    |--------------------------------------------------------------------------
    |
    | The reminder command runs daily. Without this, an organization in its
    | final week would be emailed every single morning — this is the
    | minimum number of days between two reminders to the same organization.
    |
    */
    'notify_again_after_days' => (int) env('SUBSCRIPTION_NOTIFY_AGAIN_AFTER_DAYS', 3),

    /*
    |--------------------------------------------------------------------------
    | Who to contact to renew
    |--------------------------------------------------------------------------
    |
    | Renewal is handled by a person, so the countdown banner has to say WHO
    | to talk to. Both are optional; whichever is set appears on the banner.
    |
    */
    'support_email' => env('SUPPORT_EMAIL'),
    'support_phone' => env('SUPPORT_WHATSAPP'),

];
