<?php

namespace App\Console\Commands;

use App\Services\Drafts\FormDrafts;
use Illuminate\Console\Command;

class PruneFormDrafts extends Command
{
    /** R8.4: an unfinished form entry is kept for seven days after its last Next. */
    protected $signature = 'form-drafts:prune';

    protected $description = 'Delete the unfinished form entries that are past their seven days';

    public function handle(FormDrafts $drafts): int
    {
        $this->info("Deleted {$drafts->prune()} expired form drafts.");

        return Command::SUCCESS;
    }
}
