{{-- R7.8: one report's figures, counts only. Used by the page and by the print view, so they cannot disagree. --}}
@php
    $summary = $figures['summary'] ?? [];
    $matrices = $figures['matrices'] ?? [];
    $nothing = collect($summary)->sum('count') === 0 && ($figures['median_minutes'] ?? null) === null;
@endphp

<div class="grid gap-6">
    @if ($nothing)
        <p class="rpt-note m-0 text-sm text-gray-500 dark:text-gray-400">Nothing was recorded for this report in this range.</p>
    @endif

    <dl class="m-0 grid grid-cols-[repeat(auto-fill,minmax(11rem,1fr))] gap-x-6 gap-y-2">
        @foreach ($summary as $line)
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $line['label'] }}</dt>
                <dd @class(['m-0 text-xl tabular-nums', 'text-gray-400 font-normal' => $line['count'] === 0, 'font-semibold' => $line['count'] !== 0])>{{ number_format($line['count']) }}</dd>
            </div>
        @endforeach
        @if (array_key_exists('median_minutes', $figures))
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Median time to fill</dt>
                <dd @class(['m-0 text-xl tabular-nums', 'text-gray-400 font-normal' => $figures['median_minutes'] === null, 'font-semibold' => $figures['median_minutes'] !== null])>
                    {{ $figures['median_minutes'] === null ? '—' : \Carbon\CarbonInterval::minutes($figures['median_minutes'])->cascade()->forHumans(short: true, parts: 2) }}
                </dd>
            </div>
        @endif
    </dl>

    @if (! empty($figures['places']))
        <section class="overflow-x-auto print:overflow-visible">
            <h4 class="m-0 mb-2 text-sm font-semibold">Donations</h4>
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead class="table-header-group">
                    <tr class="break-inside-avoid">
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Where</th>
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Started</th>
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Donated</th>
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Deferred</th>
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Cancelled</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($figures['places'] as $place)
                        <tr class="break-inside-avoid">
                            <td class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ $place['place'] }}</td>
                            @foreach (['started', 'donated', 'deferred', 'cancelled'] as $column)
                                <td @class(['border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700', 'text-gray-400' => $place[$column] === 0])>{{ number_format($place[$column]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    {{-- A plain table: a title, columns, and rows of a label then counts, with an optional total row. --}}
    @foreach ($figures['tables'] ?? [] as $table)
        <section class="overflow-x-auto print:overflow-visible">
            <h4 class="m-0 mb-2 text-sm font-semibold">{{ $table['title'] }}</h4>
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead class="table-header-group">
                    <tr class="break-inside-avoid">
                        @foreach ($table['columns'] as $column)
                            <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ $column }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($table['rows'] as $row)
                        <tr class="break-inside-avoid">
                            @foreach ($row as $cell)
                                <td @class(['border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700', 'text-gray-400' => $cell === 0])>{{ is_int($cell) ? number_format($cell) : $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if (! empty($table['totals']))
                    <tfoot class="[&_td]:font-semibold [&_th]:font-semibold">
                        <tr class="break-inside-avoid">
                            @foreach ($table['totals'] as $cell)
                                <td class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ is_int($cell) ? number_format($cell) : $cell }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
        </section>
    @endforeach

    @foreach ($matrices as $entry)
        @php $matrix = $entry['matrix']; @endphp
        <section class="overflow-x-auto print:overflow-visible">
            <h4 class="m-0 mb-2 text-sm font-semibold">{{ $entry['title'] }}, by blood type and component</h4>
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead class="table-header-group">
                    <tr class="break-inside-avoid">
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Blood type</th>
                        @foreach ($matrix['columns'] as $label)
                            <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ $label }}</th>
                        @endforeach
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($matrix['rows'] as $row)
                        <tr class="break-inside-avoid">
                            <td class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ $row['label'] }}</td>
                            @foreach ($row['cells'] as $count)
                                <td @class(['border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700', 'text-gray-400' => $count === 0])>{{ number_format($count) }}</td>
                            @endforeach
                            <td @class(['border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700', 'text-gray-400' => $row['total'] === 0])>{{ number_format($row['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="[&_td]:font-semibold [&_th]:font-semibold">
                    <tr class="break-inside-avoid">
                        <th class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">Total</th>
                        @foreach ($matrix['totals'] as $count)
                            <td class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ number_format($count) }}</td>
                        @endforeach
                        <td class="border-b border-gray-200 px-2 py-1.5 text-right first:text-left dark:border-gray-700">{{ number_format($matrix['total']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </section>
    @endforeach
</div>
