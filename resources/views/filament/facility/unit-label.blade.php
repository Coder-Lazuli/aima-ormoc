{{-- R8.2: the blood unit label, exactly as it is printed. --}}
<style>
    .unit-label {
        box-sizing: border-box;
        width: 100mm;
        padding: 4mm;
        border: 1px solid #000;
        background: #fff;
        color: #000;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 10pt;
        line-height: 1.3;
    }

    .unit-label * {
        box-sizing: border-box;
    }

    .unit-label .facility {
        font-size: 12pt;
        font-weight: 700;
        text-align: center;
        text-transform: uppercase;
    }

    .unit-label .serial {
        margin-top: 2mm;
    }

    .unit-label .serial .value {
        display: block;
        font-family: "Courier New", monospace;
        font-size: 10pt;
        font-weight: 700;
        word-break: break-all;
    }

    .unit-label .group {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        margin: 2mm 0;
        border-top: 1px solid #000;
        border-bottom: 1px solid #000;
        padding: 1.5mm 0;
    }

    .unit-label .type {
        font-size: 22pt;
        font-weight: 700;
        line-height: 1;
    }

    .unit-label .component {
        font-size: 13pt;
        font-weight: 700;
        text-align: right;
        text-transform: uppercase;
    }

    .unit-label .row {
        display: flex;
        justify-content: space-between;
        gap: 4mm;
    }

    .unit-label .statement {
        margin-top: 2mm;
    }

    /* The instructions run beside the QR code, which sits at the bottom right. Its box includes the code's own quiet
       border, so nothing is printed closer to it than that. */
    .unit-label .bottom {
        display: flex;
        align-items: flex-end;
        gap: 4mm;
        margin-top: 2mm;
    }

    .unit-label .statements {
        flex: 1 1 auto;
        min-width: 0;
        font-size: 10pt;
    }

    .unit-label .qr {
        flex: 0 0 28mm;
        width: 28mm;
        height: 28mm;
        margin-left: auto;
    }

    /* The serial-only label: the code with the serial number beneath it, both centred. */
    .unit-label .plain {
        display: flex;
        flex-direction: column;
        align-items: center;
    }

    .unit-label .plain .qr {
        margin-left: 0;
    }

    .unit-label .plain .value {
        margin-top: 1mm;
        font-family: "Courier New", monospace;
        font-size: 10pt;
        font-weight: 700;
        text-align: center;
        white-space: nowrap;
    }

    @page {
        margin: 5mm;
    }
</style>
<div class="unit-label">
    @if ($full)
        <div class="facility">{{ $fields['facility'] }}</div>
        <div class="serial"><span>Serial number</span><span class="value">{{ $fields['serial'] }}</span></div>
        <div class="group">
            <span class="type">{{ $fields['blood_type'] }}</span>
            <span class="component">{{ $fields['component'] }}</span>
        </div>
        <div class="row"><span>Anticoagulant</span><strong>{{ $fields['anticoagulant'] }}</strong></div>
        @if ($fields['additive'] !== null)
            <div class="row"><span>Additive solution</span><strong>{{ $fields['additive'] }}</strong></div>
        @endif
        <div class="row"><span>Collected</span><strong>{{ $fields['collected'] }}</strong></div>
        <div class="row"><span>Expires</span><strong>{{ $fields['expires'] }}</strong></div>
        <div>Volume: <strong>approx. {{ $fields['volume'] }} mL</strong></div>
        <div>Store at <strong>{{ $fields['min_temp'] }}°C</strong> to <strong>{{ $fields['max_temp'] }}°C</strong>
        </div>
        {{-- The tested-non-reactive statement takes the label's whole width; the instructions run beside the QR code. --}}
        <div class="statement"><strong>DONATION TESTED NON-REACTIVE TO:</strong> HIV 1&amp;2 Ag/Ab, HBsAg, HCV Ag/Ab,
            MALARIA Ag and Ab, and SYPHILIS Ab</div>
        <div class="bottom">
            <div class="statements">
                <strong>TRANSFUSION INSTRUCTIONS:</strong>
                <div>1. PROPERLY IDENTIFY INTENDED RECIPIENT.</div>
                <div>2. DO NOT USE IF CONTENTS SHOW VISIBLE SIGNS OF DETERIORATION.</div>
            </div>
            <div class="qr">{!! $qr !!}</div>
        </div>
    @else
        <div class="plain">
            <div class="qr">{!! $qr !!}</div>
            <div class="value">{{ $fields['serial'] }}</div>
        </div>
    @endif
</div>
