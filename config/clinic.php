<?php

return ['ajo_input_vat' => env('CLINIC_AJO_INPUT_VAT'), 'sync' => env('CLINIC_TRANSFER_SYNC', false), 'approved' => array_filter(explode(',', env('CLINIC_APPROVED_ROUTES', '')))];
