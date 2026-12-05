<!doctype html>
{{-- R7.8, R7.9: a report as a PDF. Counts only. Plain tables: the PDF renderer has no grid layout, so this is not the print view. --}}
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $meta['title'] }}</title>
    <style>
        @page { margin: 16mm 12mm 18mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #000; font-size: 9pt; }
        h1 { font-size: 15pt; margin: 0 0 2mm; }
        .letterhead { margin: 0 0 5mm; padding-bottom: 3mm; border-bottom: 1.5px solid #000; }
        .letterhead td { padding: 0 4mm 2mm 0; border: 0; text-align: left; vertical-align: middle; }
        .letterhead img { height: 14mm; width: auto; }
        .letterhead .name { font-size: 12pt; font-weight: bold; }
        .letterhead .line { font-size: 8pt; color: #555; }
        .letterhead-rule { margin: 0 0 5mm; padding-bottom: 1mm; border-bottom: 1.5px solid #000; }
        .letterhead td.side { padding: 0 0 2mm; }
        .letterhead td.left { text-align: right; padding-right: 4mm; }
        .letterhead td.right { text-align: left; padding-left: 4mm; }
        .letterhead td.centre { text-align: center; padding: 0 0 2mm; }
        .letterhead .place { font-size: 9pt; color: #333; }
        h2 { font-size: 10pt; margin: 6mm 0 2mm; }
        .meta { margin: 0 0 3mm; font-size: 8pt; color: #333; }
        .confidential { margin: 0 0 4mm; padding: 2mm 3mm; border: 1px solid #000; font-size: 8pt; }
        .nothing { font-size: 9pt; color: #555; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 1.5mm 2mm; text-align: right; border-bottom: 1px solid #999; }
        th:first-child, td:first-child { text-align: left; }
        tfoot td, tfoot th { font-weight: bold; }
    </style>
</head>
<body>
    {{-- R7.8, R7.9: who the report is from. A facility's report is a centred block of three lines (name, place, system name)
         with the facility's logo beside its left edge and the system's mark beside its right edge. The app administrator's
         has the mark beside its name. --}}
    @if (array_key_exists('brandLogo', $meta))
        @php($side = \App\Services\Reports\ReportHeader::sideMm($meta['logo'] ?? null, $meta['brandLogo'] ?? null))
        <div class="letterhead-rule">
            {{-- No width on the table itself: the PDF renderer then takes it from the cells, and centres it; a width here made it shrink the middle cell. --}}
            <table class="letterhead" style="table-layout: fixed; width: auto; margin: 0 auto; padding: 0; border: 0;">
                <tr>
                    <td class="side left" style="width: {{ $side }}mm;">@if (! empty($meta['logo']))@php($size = \App\Services\Reports\ReportHeader::sizeMm($meta['logo']))<img src="{{ $meta['logo'] }}" alt="" style="width: {{ $size['width'] }}mm; height: {{ $size['height'] }}mm;">@endif</td>
                    <td class="centre" style="width: 120mm;">
                        <div class="name">{{ $meta['headerName'] ?? $meta['owner'] }}</div>
                        @if (! empty($meta['headerPlace']))
                            <div class="place">{{ $meta['headerPlace'] }}</div>
                        @endif
                        @if (! empty($meta['headerLine']))
                            <div class="line">{{ $meta['headerLine'] }}</div>
                        @endif
                    </td>
                    <td class="side right" style="width: {{ $side }}mm;">@if (! empty($meta['brandLogo']))@php($size = \App\Services\Reports\ReportHeader::sizeMm($meta['brandLogo']))<img src="{{ $meta['brandLogo'] }}" alt="" style="width: {{ $size['width'] }}mm; height: {{ $size['height'] }}mm;">@endif</td>
                </tr>
            </table>
        </div>
    @else
        <table class="letterhead">
            <tr>
                @if (! empty($meta['logo']))
                    <td style="width: 1%; white-space: nowrap;"><img src="{{ $meta['logo'] }}" alt=""></td>
                @endif
                <td>
                    <div class="name">{{ $meta['headerName'] ?? $meta['owner'] }}</div>
                    @if (! empty($meta['headerLine']))
                        <div class="line">{{ $meta['headerLine'] }}</div>
                    @endif
                </td>
            </tr>
        </table>
    @endif
    <h1>{{ $meta['title'] }}</h1>
    <p class="meta">
        {{ $meta['owner'] }} &middot; {{ $meta['range'] }}<br>
        Downloaded by {{ $meta['printedBy'] }} on {{ $meta['printedAt'] }}
    </p>
    <p class="confidential">Confidential. {{ $meta['note'] }}</p>

    @if ($layout['empty'])
        <p class="nothing">Nothing was recorded for this report in this range.</p>
    @endif

    @foreach ($layout['sections'] as $section)
        <h2>{{ $section['title'] }}</h2>
        <table>
            <thead>
                <tr>
                    @foreach ($section['columns'] as $column)
                        <th>{{ $column }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($section['rows'] as $row)
                    <tr>
                        @foreach ($row as $cell)
                            <td>{{ is_int($cell) ? number_format($cell) : $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            @if ($section['totals'] !== null)
                <tfoot>
                    <tr>
                        @foreach ($section['totals'] as $cell)
                            <td>{{ is_int($cell) ? number_format($cell) : $cell }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            @endif
        </table>
    @endforeach
</body>
</html>
