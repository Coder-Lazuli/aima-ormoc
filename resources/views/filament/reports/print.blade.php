{{-- R7.8, R7.9: a report as it is printed. Counts only; the print is audited. --}}
<style>
    @page {
        margin: 16mm 12mm 18mm;
        @bottom-right { content: "Page " counter(page) " of " counter(pages); font-size: 9pt; color: #555; }
    }
</style>

<div class="text-[10pt] text-black [font-family:Arial,Helvetica,sans-serif] [&_dt]:text-[#333] [&_.rpt-note]:text-[#333] [&_td]:border-[#999] [&_th]:border-[#999]">
    {{-- R7.8, R7.9: who the report is from. A facility's report is a centred block of three lines (name, place, system name)
         with the facility's logo beside its left edge and the system's mark beside its right edge. The app administrator's
         has the mark beside its name. Inline styles: this view is printed in a frame with no build of its own. --}}
    @if (array_key_exists('brandLogo', get_defined_vars()))
        @php($side = \App\Services\Reports\ReportHeader::sideMm($logo ?? null, $brandLogo ?? null))
        <div style="margin: 0 0 5mm; padding-bottom: 3mm; border-bottom: 1.5px solid #000;">
            <div style="display: grid; grid-template-columns: {{ $side }}mm 120mm {{ $side }}mm; column-gap: 4mm; justify-content: center; align-items: center;">
                <div style="justify-self: end;">@if (! empty($logo))@php($size = \App\Services\Reports\ReportHeader::sizeMm($logo))<img src="{{ $logo }}" alt="" style="width: {{ $size['width'] }}mm; height: {{ $size['height'] }}mm;">@endif</div>
                <div style="text-align: center;">
                    <div style="font-size: 12pt; font-weight: bold;">{{ $headerName ?? $owner }}</div>
                    @if (! empty($headerPlace))
                        <div style="font-size: 9pt; color: #333;">{{ $headerPlace }}</div>
                    @endif
                    @if (! empty($headerLine))
                        <div style="font-size: 8pt; color: #555;">{{ $headerLine }}</div>
                    @endif
                </div>
                <div style="justify-self: start;">@if (! empty($brandLogo))@php($size = \App\Services\Reports\ReportHeader::sizeMm($brandLogo))<img src="{{ $brandLogo }}" alt="" style="width: {{ $size['width'] }}mm; height: {{ $size['height'] }}mm;">@endif</div>
            </div>
        </div>
    @else
        <div style="display: flex; align-items: center; gap: 4mm; margin: 0 0 5mm; padding-bottom: 3mm; border-bottom: 1.5px solid #000;">
            @if (! empty($logo))
                <img src="{{ $logo }}" alt="" style="height: 14mm; width: auto;">
            @endif
            <div>
                <div style="font-size: 12pt; font-weight: bold;">{{ $headerName ?? $owner }}</div>
                @if (! empty($headerLine))
                    <div style="font-size: 8pt; color: #555;">{{ $headerLine }}</div>
                @endif
            </div>
        </div>
    @endif

    <h1 class="m-0 mb-[2mm] text-[16pt] font-bold">{{ $title }}</h1>
    <p class="m-0 mb-[3mm] text-[9pt] text-[#333]">
        {{ $owner }} &middot; {{ $range }}<br>
        Printed by {{ $printedBy }} on {{ $printedAt }}
    </p>
    <p class="m-0 mb-[6mm] border border-black px-[3mm] py-[2mm] text-[9pt]">Confidential. {{ $note }}</p>

    @include('filament.reports.body', ['figures' => $figures])
</div>
