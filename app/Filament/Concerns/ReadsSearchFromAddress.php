<?php

namespace App\Filament\Concerns;

use Livewire\Attributes\Url;

/**
 * B168: a list opens with its search filled in when the address carries `?search=`, which is how the header search's "See all" leads to
 * the list that holds every match. The list's own search then works as usual; the box and the address stay together.
 */
trait ReadsSearchFromAddress
{
    #[Url(as: 'search')]
    public $tableSearch = '';
}
