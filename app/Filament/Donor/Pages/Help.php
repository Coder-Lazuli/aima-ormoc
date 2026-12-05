<?php

namespace App\Filament\Donor\Pages;

use App\Support\Help\DonorHelpContent;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The FAQ and the donation guide, for a donor already signed in. The same content, word for word, as the guest pages
 * and the donor app (`DonorHelpContent`), so the three never say different things. General information: staff decide
 * eligibility at screening.
 */
class Help extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'help';

    protected static ?string $title = 'Help';

    protected static ?string $navigationLabel = 'Help';

    public function content(Schema $schema): Schema
    {
        $help = app(DonorHelpContent::class);

        return $schema->columns(1)->components([
            Callout::make('General information')
                ->description($help->notice())
                ->info()
                ->icon(Heroicon::OutlinedInformationCircle),
            Section::make('Frequently asked questions')
                ->schema(array_map(
                    fn (string $category): Section => Section::make($category)
                        ->compact()
                        ->schema(array_map(
                            fn (array $faq): Section => Section::make($faq['question'])
                                ->compact()
                                ->collapsible()
                                ->collapsed()
                                ->schema([
                                    TextEntry::make("faq_{$faq['id']}")->hiddenLabel()->state($faq['answer']),
                                ]),
                            array_values(array_filter($help->faqs(), fn (array $faq): bool => $faq['category'] === $category)),
                        )),
                    $help->faqCategories(),
                )),
            Section::make('Can I donate today?')
                ->description('Basic requirements for a standard whole blood donation.')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema(array_map(
                        fn (array $item, int $index): TextEntry => TextEntry::make("requirement_{$index}")
                            ->label($item['title'])
                            ->state($item['description']),
                        $help->requirements(),
                        array_keys($help->requirements()),
                    )),
                ]),
            Section::make('What to expect on donation day')
                ->description('The complete on-site process takes approximately 30–45 minutes, with the blood draw taking less than 10 minutes.')
                ->schema(array_map(
                    fn (string $phase): Section => Section::make($phase)
                        ->compact()
                        ->schema(array_map(
                            fn (array $step): TextEntry => TextEntry::make("step_{$step['step']}")
                                ->label("{$step['step']}. {$step['title']}")
                                ->state($step['description']),
                            array_values(array_filter($help->steps(), fn (array $step): bool => $step['phase'] === $phase)),
                        )),
                    $help->phases(),
                )),
        ]);
    }
}
