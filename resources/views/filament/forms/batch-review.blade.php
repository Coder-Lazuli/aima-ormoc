{{--
    The Review step of Create batch and of Add units: a rectangle that says what is being made ("New Batch", "Batch: <id>"), with
    what it is for inside (the request's clipboard, the paper request's, or the facility's name) and the units chosen, all only
    shown. The title sits in the top border, as a fieldset's legend does. What it is for and the units share a row on a wide
    screen, the units in the wider column.

    Variables:
      $title         the legend
      $sectionLabel  the heading of what it is for: Request, Paper request or Facility
      $request       the card of the request (OpenRequestFinder::cardFor, with its url), or null; `total` is what it asks for
      $paper         the paper request that will be made: facility, physician, patient, group; or null
      $facility      the facility's name for another facility's stock, or null
      $units         the cards of the chosen units (UnitCard, with their url); when managing, the ones that stay
      $managing      true on Manage units: the units are then shown as adding, taking out and staying
      $adding        the cards of the units that will be added (when managing)
      $removing      the cards of the units that will be taken out (when managing)
      $declining     the cards of other facilities' units that will be declined (Manage units on a request)
      $removingLabel, $stayingLabel  the headings of those two lists when they are not "Taking out" and "Staying"
--}}
<fieldset class="rounded-xl border-2 border-gray-950 px-4 pb-4 pt-1 dark:border-gray-200">
    <legend class="px-2 text-sm font-bold text-gray-950 dark:text-white">{{ $title }}</legend>

    {{-- On a wide screen a request's or a paper request's clipboard is the narrow left column and the units the wider right one, side by side. For a facility's stock there is only its name, so it is stacked above the units. --}}
    <div @class(['grid gap-5', 'lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)] lg:items-start' => $request || $paper])>
        @if ($request || $paper || $facility)
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $sectionLabel }}</h3>

                @if ($request)
                    <div class="w-full pt-3">
                        <x-request-clipboard :passive="true">
                            <div class="flex flex-wrap items-center justify-center gap-2">
                                @if ($request['emergency'])
                                    <x-filament::badge color="danger" class="px-3 py-1 text-xl font-bold">{{ $request['type'] }} Emergency</x-filament::badge>
                                @else
                                    <x-filament::badge color="gray" class="px-3 py-1 text-xl font-bold text-gray-950! dark:text-white!">{{ $request['type'] }}</x-filament::badge>
                                @endif
                            </div>
                            <div class="break-words text-center text-sm font-semibold text-gray-950 dark:text-white">{{ $request['title'] }}</div>
                            <div class="text-center text-sm text-gray-600 dark:text-gray-400">Asks for: {{ $request['total'] }}</div>
                            <x-slot:footer>
                                Requested {{ $request['requested'] }} ·
                                <a class="underline hover:text-primary-600 dark:hover:text-primary-400" href="{{ $request['url'] }}" target="_blank" rel="noopener" title="{{ $request['id'] }}">{{ $request['short'] }}</a>
                            </x-slot:footer>
                        </x-request-clipboard>
                    </div>
                @elseif ($paper)
                    <div class="w-full pt-3">
                        <x-request-clipboard :passive="true">
                            <div class="flex flex-wrap items-center justify-center gap-2">
                                <x-filament::badge color="gray" class="px-3 py-1 text-xl font-bold text-gray-950! dark:text-white!">{{ $paper['group'] }}</x-filament::badge>
                            </div>
                            <div class="break-words text-center text-sm font-semibold text-gray-950 dark:text-white">{{ $paper['patient'] }}</div>
                            <div class="text-center text-sm text-gray-600 dark:text-gray-400">Physician: {{ $paper['physician'] }}</div>
                            <div class="text-center text-sm text-gray-600 dark:text-gray-400">For {{ $paper['facility'] }}</div>
                            <x-slot:footer>New paper request</x-slot:footer>
                        </x-request-clipboard>
                    </div>
                @else
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $facility }}</p>
                @endif
            </section>
        @endif

        @if ($managing ?? false)
            <div class="grid gap-5">
                @if (($adding ?? []) === [] && ($removing ?? []) === [] && ($declining ?? []) === [])
                    <p class="text-sm text-gray-600 dark:text-gray-400">Nothing changes: the batch keeps the units it has.</p>
                @endif

                @if (($adding ?? []) !== [])
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Adding <span class="font-normal text-gray-600 dark:text-gray-400">({{ count($adding) }})</span>
                </h3>

                {{-- As many bags to a row as fit, each about as wide as in the unit selection. --}}
                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-x-4 gap-y-5 pt-2">
                    @foreach ($adding as $card)
                        <div x-data="{ card: @js($card) }" class="contents">
                            <x-unit-bag :passive="true">
                                @include('filament.forms.partials.unit-label')
                                <x-slot:footer>
                                    @include('filament.forms.partials.unit-serial')
                                </x-slot:footer>
                            </x-unit-bag>
                        </div>
                    @endforeach
                </div>
            </section>
                @endif

                @if (($removing ?? []) !== [])
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ $removingLabel ?? 'Taking out' }} <span class="font-normal text-gray-600 dark:text-gray-400">({{ count($removing) }})</span>
                </h3>

                {{-- As many bags to a row as fit, each about as wide as in the unit selection. --}}
                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-x-4 gap-y-5 pt-2">
                    @foreach ($removing as $card)
                        <div x-data="{ card: @js($card) }" class="contents">
                            <x-unit-bag :passive="true">
                                @include('filament.forms.partials.unit-label')
                                <x-slot:footer>
                                    @include('filament.forms.partials.unit-serial')
                                </x-slot:footer>
                            </x-unit-bag>
                        </div>
                    @endforeach
                </div>
            </section>
                @endif

                @if (($declining ?? []) !== [])
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Declined from other facilities <span class="font-normal text-gray-600 dark:text-gray-400">({{ count($declining) }})</span>
                </h3>

                {{-- As many bags to a row as fit, each about as wide as in the unit selection. --}}
                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-x-4 gap-y-5 pt-2">
                    @foreach ($declining as $card)
                        <div x-data="{ card: @js($card) }" class="contents">
                            <x-unit-bag :passive="true">
                                @include('filament.forms.partials.unit-label')
                                <x-slot:footer>
                                    @include('filament.forms.partials.unit-serial')
                                </x-slot:footer>
                            </x-unit-bag>
                        </div>
                    @endforeach
                </div>
            </section>
                @endif

                @if ($units !== [])
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ $stayingLabel ?? 'Staying' }} <span class="font-normal text-gray-600 dark:text-gray-400">({{ count($units) }})</span>
                </h3>

                {{-- As many bags to a row as fit, each about as wide as in the unit selection. --}}
                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-x-4 gap-y-5 pt-2">
                    @foreach ($units as $card)
                        <div x-data="{ card: @js($card) }" class="contents">
                            <x-unit-bag :passive="true">
                                @include('filament.forms.partials.unit-label')
                                <x-slot:footer>
                                    @include('filament.forms.partials.unit-serial')
                                </x-slot:footer>
                            </x-unit-bag>
                        </div>
                    @endforeach
                </div>
            </section>
                @endif
            </div>
        @else
            <section class="grid content-start gap-2">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    Units <span class="font-normal text-gray-600 dark:text-gray-400">({{ count($units) }})</span>
                </h3>

                @if ($units === [])
                    <p class="text-sm text-gray-600 dark:text-gray-400">No unit added.</p>
                @endif

                {{-- As many bags to a row as fit, each about as wide as in the unit selection. --}}
                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-x-4 gap-y-5 pt-2">
                    @foreach ($units as $card)
                        <div x-data="{ card: @js($card) }" class="contents">
                            <x-unit-bag :passive="true">
                                @include('filament.forms.partials.unit-label')
                                <x-slot:footer>
                                    @include('filament.forms.partials.unit-serial')
                                </x-slot:footer>
                            </x-unit-bag>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</fieldset>
