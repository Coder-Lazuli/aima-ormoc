{{-- R4.2.10: the receiving copy of a batch, exactly as it is printed (BatchReceivingCopy). --}}
<style>
    .receiving-copy {
        box-sizing: border-box;
        width: 100%;
        background: #fff;
        color: #000;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 10pt;
        line-height: 1.35;
    }

    .receiving-copy * {
        box-sizing: border-box;
    }

    .receiving-copy table {
        width: 100%;
        border-collapse: collapse;
    }

    .receiving-copy .head td {
        vertical-align: middle;
    }

    .receiving-copy .head .logo {
        width: 42mm;
    }

    .receiving-copy .head .logo img {
        display: block;
    }

    .receiving-copy .head .title {
        padding: 0 4mm;
        text-align: center;
    }

    .receiving-copy .head .title strong {
        display: block;
        font-size: 17pt;
        letter-spacing: 0.03em;
        text-transform: uppercase;
    }

    .receiving-copy .head .qr {
        width: 30mm;
        text-align: center;
    }

    .receiving-copy .qrbox {
        width: 30mm;
        height: 30mm;
    }

    .receiving-copy .qrcode {
        margin-top: 0.5mm;
        font-family: "Courier New", monospace;
        font-size: 8pt;
        font-weight: 700;
    }

    .receiving-copy .meta {
        margin-top: 4mm;
        border-top: 1.5px solid #000;
        border-bottom: 1.5px solid #000;
    }

    .receiving-copy .meta td {
        padding: 2mm 0;
        vertical-align: bottom;
    }

    .receiving-copy .mono {
        font-family: "Courier New", monospace;
        font-weight: 700;
    }

    .receiving-copy .blank {
        display: inline-block;
        min-width: 62mm;
        border-bottom: 1px solid #000;
    }

    /* The two boxes are one row that stretches both to the taller, so they are always the same height. */
    .receiving-copy .parties {
        display: flex;
        align-items: stretch;
        gap: 4mm;
        margin-top: 4mm;
    }

    .receiving-copy .party {
        flex: 1 1 0;
        min-width: 0;
        min-height: 24mm;
        border: 1px solid #000;
        padding: 2.5mm 3mm;
    }

    .receiving-copy .party .role {
        font-size: 8pt;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .receiving-copy .party .name {
        margin: 0.5mm 0 1mm;
        font-weight: 700;
        line-height: 1.2;
    }

    .receiving-copy .group {
        margin-top: 5mm;
        break-inside: avoid;
    }

    .receiving-copy .group h2 {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        margin: 0;
        border: 1px solid #000;
        background: #e6e6e6;
        padding: 1.5mm 3mm;
        font-size: 12pt;
    }

    .receiving-copy .group h2 span {
        font-size: 9pt;
        font-weight: 400;
    }

    .receiving-copy .group table {
        table-layout: fixed;
    }

    .receiving-copy .group th,
    .receiving-copy .group td {
        overflow-wrap: anywhere;
        border: 1px solid #000;
        border-top: 0;
        padding: 1.5mm 1.5mm;
        text-align: left;
        vertical-align: top;
    }

    .receiving-copy .group th {
        font-size: 8.5pt;
        text-transform: uppercase;
    }

    /* Two narrow columns for the receiver to tick by hand: the unit came ("Received") or it did not ("Not"). */
    .receiving-copy .group th.tick {
        padding-left: 1mm;
        padding-right: 1mm;
        font-size: 7.5pt;
        text-align: center;
        text-transform: none;
    }

    .receiving-copy .group td.tick {
        padding-left: 1mm;
        padding-right: 1mm;
        text-align: center;
        vertical-align: middle;
    }

    .receiving-copy .box {
        display: inline-block;
        width: 4mm;
        height: 4mm;
        border: 1px solid #000;
        vertical-align: middle;
    }

    .receiving-copy .group tr {
        break-inside: avoid;
    }

    .receiving-copy .total {
        margin-top: 4mm;
        font-size: 11pt;
        font-weight: 700;
        text-align: right;
    }

    /* The sign-off lines: no borders but the underlines; two blank lines above each underline are for the signing. */
    .receiving-copy .signoff {
        margin-top: 8mm;
        border-collapse: separate;
        border-spacing: 8mm 0;
        table-layout: fixed;
        width: calc(100% + 16mm);
        margin-left: -8mm;
        break-inside: avoid;
    }

    .receiving-copy .signoff td {
        padding: 0;
        text-align: center;
        vertical-align: top;
    }

    .receiving-copy .signoff td.line {
        height: 14mm;
        border-bottom: 1px solid #000;
    }

    .receiving-copy .signoff td.who {
        padding-top: 1mm;
        padding-bottom: 6mm;
    }

    .receiving-copy .signoff td.who strong {
        display: block;
        font-weight: 400;
    }

    @page {
        size: A4 portrait;
        margin: 12mm;
    }
</style>

<div class="receiving-copy">
    <table class="head">
        <tr>
            <td class="logo">
                @if ($logo)
                    <img src="{{ $logo }}" alt="" style="width: {{ $logoSize['width'] }}mm; height: {{ $logoSize['height'] }}mm;">
                @endif
            </td>
            <td class="title">
                <strong>Receiving copy</strong>
                Blood units batch
            </td>
            <td class="qr">
                <div class="qrbox">{!! $qr !!}</div>
                <div class="qrcode">{{ $batch['short'] }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td>Batch <span class="mono">{{ $batch['id'] }}</span></td>
            <td style="text-align: right;">Printed on <strong>{{ $printedOn }}</strong></td>
        </tr>
        <tr>
            <td colspan="2">Handed to the courier on <span class="blank">&nbsp;</span></td>
        </tr>
        <tr>
            <td colspan="2" style="padding-top: 0; font-size: 9pt;">
                @if ($handoff)
                    System hand-off recorded at <strong>{{ $handoff }}</strong>. Units are listed as handed over; later changes are not shown.
                @else
                    System hand-off not recorded yet.
                @endif
            </td>
        </tr>
    </table>

    <div class="parties">
        @foreach ([['role' => 'From, the sending facility', 'party' => $sender], ['role' => 'To, the receiving facility', 'party' => $receiver]] as $side)
            <div class="party">
                <div class="role">{{ $side['role'] }}</div>
                <div class="name" style="font-size: {{ $side['party']['nameSize'] }};">{{ $side['party']['name'] }}</div>
                @if ($side['party']['address'])
                    <div>{{ $side['party']['address'] }}</div>
                @endif
                @foreach ($side['party']['contacts'] as $contact)
                    <div>{{ $contact }}</div>
                @endforeach
            </div>
        @endforeach
    </div>

    @foreach ($groups as $group)
        <div class="group">
            <h2>{{ $group['type'] }} <span>{{ $group['count'] }} {{ $group['count'] === 1 ? 'unit' : 'units' }}</span></h2>
            <table>
                <thead>
                    <tr>
                        <th style="width: 40%;">Unit number</th>
                        <th style="width: 13%;">Component</th>
                        <th style="width: 17%;">Collected</th>
                        <th style="width: 17%;">Expires</th>
                        <th class="tick" style="width: 7.5%;">Received</th>
                        <th class="tick" style="width: 5.5%;">Not</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($group['units'] as $unit)
                        <tr>
                            <td class="mono" style="font-size: 9pt;">{{ $unit['serial'] }}</td>
                            <td style="font-size: 9pt;">{{ $unit['component'] }}</td>
                            <td style="font-size: 8pt;">{{ $unit['collected'] }}</td>
                            <td style="font-size: 8pt;">{{ $unit['expires'] }}</td>
                            <td class="tick"><span class="box"></span></td>
                            <td class="tick"><span class="box"></span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <div class="total">Total: {{ $total }} {{ $total === 1 ? 'unit' : 'units' }}</div>

    <table class="signoff">
        <colgroup>
            <col style="width: 68%;">
            <col style="width: 32%;">
        </colgroup>
        <tr>
            <td class="line"></td>
            <td class="line"></td>
        </tr>
        <tr>
            <td class="who">Authorized Personnel<strong>{{ $sender['name'] }}</strong>Signature over printed name.</td>
            <td class="who">Date</td>
        </tr>
        <tr>
            <td class="line"></td>
            <td class="line"></td>
        </tr>
        <tr>
            <td class="who">Authorized Personnel<strong>{{ $receiver['name'] }}</strong>Signature over printed name.</td>
            <td class="who">Date</td>
        </tr>
    </table>
</div>
