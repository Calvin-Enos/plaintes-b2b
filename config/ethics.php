<?php

return [

    /*
    | 32 octets encodés en base64. Jamais stockée en base ni versionnée.
    | Générer : php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
    */
    'master_key' => env('ETHICS_MASTER_KEY', ''),

];
