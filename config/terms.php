<?php

/*
| Who the Terms and Data Privacy Notice name as the Data Protection Officer (Sections 10, 17 and 18 of
| docs/official/terms-and-conditions.md). They are the installation's own, so they live in .env and not in the document.
*/
return [
    'dpo' => [
        'name' => env('DPO_NAME') ?: '[DPO_NAME is not set]',
        'email' => env('DPO_EMAIL') ?: '[DPO_EMAIL is not set]',
        'address' => env('DPO_ADDRESS') ?: '[DPO_ADDRESS is not set]',
    ],
];
