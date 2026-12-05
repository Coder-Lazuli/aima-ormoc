<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\HelpResource;
use App\Support\Help\DonorHelpContent;

class HelpController extends Controller
{
    /**
     * The FAQ and the donation guide, the same content as the guest pages and the donor panel's Help page. Nothing
     * private is in it, so it needs no sign-in.
     */
    public function show(DonorHelpContent $help): HelpResource
    {
        return new HelpResource($help);
    }
}
