<?php

/*
|--------------------------------------------------------------------------
| Drug families for the allergy alert
|--------------------------------------------------------------------------
|
| When a patient's recorded allergy names a family below (for example "penicillin"), writing any drug of
| that family in a prescription raises the alert, even under another name (amoxicillin is a penicillin).
| Anything else is matched only by the words typed: an allergy to "latex" alerts on a drug named "latex".
|
| This list is deliberately SHORT and kept here, in one readable place, so the clinic's doctors can review
| it and ask for more families. Words are matched as parts of the drug's name, in lower case.
| The alert is a prompt, never a replacement for the doctor's own check.
|
*/

return [
    'families' => [
        'penicillin' => [
            'penicillin', 'amoxicillin', 'ampicillin', 'flucloxacillin', 'cloxacillin', 'dicloxacillin', 'piperacillin', 'augmentin', 'amoxil',
            'بنسلين', 'بينيسيلين', 'أموكسيسيلين', 'اموكسيسيلين', 'أمبيسيلين', 'امبيسيلين', 'أوجمنتين', 'اوجمنتين',
        ],
    ],
];
