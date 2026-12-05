<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\TermsDocumentResource;
use App\Support\Terms\TermsDocumentBlocks;

class TermsController extends Controller
{
    /**
     * The official Terms and Data Privacy Notice (R1.15): the same document the web shows, as blocks. Open to a donor
     * who has not accepted them yet, since reading them is what the gate is for.
     */
    public function show(): TermsDocumentResource
    {
        return new TermsDocumentResource(TermsDocumentBlocks::current());
    }
}
