<?php

return [

    // What a page showed is kept in the browser for the Back button. It is kept locked with a key, and signing out throws the key away,
    // so the next person on a shared computer cannot go back to a patient's file.
    'history' => [
        'encrypt' => true,
    ],

];
