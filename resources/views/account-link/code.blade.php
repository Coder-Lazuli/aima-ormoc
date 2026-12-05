@extends('account-link.layout')

@section('title', 'Enter your code')

@section('content')
    <h1>Enter your code</h1>
    <p class="muted">If {{ $number }} belongs to an account, we have texted it a 6-digit code. Delivery may take a few minutes. Type the code below to go on and choose your password.</p>

    <form method="POST" action="{{ route('account-link.code.submit') }}" data-pending-label="Checking…">
        @csrf
        @if ($panel)<input type="hidden" name="panel" value="{{ $panel }}">@endif

        <div class="field">
            <label id="code-label">6-digit code</label>
            <div class="code-boxes" data-code-boxes role="group" aria-labelledby="code-label">
                @for ($i = 0; $i < 6; $i++)
                    <input class="code-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="{{ $i === 0 ? 'one-time-code' : 'off' }}" aria-label="Digit {{ $i + 1 }} of 6" data-code-digit @if ($i === 0) autofocus @endif>
                @endfor
            </div>
            <noscript><input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456"></noscript>
            @error('code')<div class="error">{{ $message }}</div>@enderror
            <div class="muted">The code lasts 15 minutes and stops working after a few wrong tries.</div>
        </div>

        <button type="submit">Next</button>
        <p class="muted form-status" role="status" aria-live="polite" aria-atomic="true"></p>
    </form>

    <form method="POST" action="{{ route('account-link.request.submit') }}" style="margin-top: 1rem;" data-pending-label="Sending…">
        @csrf
        @if ($panel)<input type="hidden" name="panel" value="{{ $panel }}">@endif
        <input type="hidden" name="contact" value="{{ $contact }}">
        <p class="muted">No code yet? <button type="submit" class="link">Send a new code</button> or <a href="{{ route('account-link.request', array_filter(['panel' => $panel])) }}">use another number</a>.</p>
        <p class="muted form-status" role="status" aria-live="polite" aria-atomic="true"></p>
    </form>

    @if ($signInUrl)
        <p style="margin-top: 1rem;"><a href="{{ $signInUrl }}">Back to sign in</a></p>
    @endif
@endsection

@push('scripts')
    <script>
        // The six boxes behave as the panels' code input does: a digit moves on to the next box, Backspace and the arrows
        // move back and forth, a pasted code fills them all, and a full code is sent at once. The hidden field is what is
        // posted. This script runs before the page's form handler, so an unfinished code is stopped before it counts as sent.
        (() => {
            const root = document.querySelector('[data-code-boxes]');
            if (! root) {
                return;
            }

            const form = root.closest('form');
            const boxes = Array.from(root.querySelectorAll('[data-code-digit]'));
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'code';
            form.appendChild(hidden);

            const sync = () => { hidden.value = boxes.map((box) => box.value).join(''); };
            const complete = () => boxes.every((box) => box.value !== '');
            const focusBox = (i) => {
                const box = boxes[Math.max(0, Math.min(boxes.length - 1, i))];
                box.focus();
                box.select();
            };
            const send = () => {
                form.requestSubmit();
                boxes.forEach((box) => { box.disabled = true; });
            };

            boxes.forEach((box, i) => {
                box.addEventListener('focus', () => box.select());
                box.addEventListener('input', () => {
                    box.value = box.value.replace(/\D/g, '').slice(-1);
                    sync();
                    if (box.value !== '') {
                        focusBox(i + 1);
                        if (complete()) {
                            send();
                        }
                    }
                });
                box.addEventListener('keydown', (event) => {
                    if (event.key === 'Backspace' && box.value === '' && i > 0) {
                        event.preventDefault();
                        boxes[i - 1].value = '';
                        sync();
                        focusBox(i - 1);
                    } else if (event.key === 'ArrowLeft') {
                        event.preventDefault();
                        focusBox(i - 1);
                    } else if (event.key === 'ArrowRight') {
                        event.preventDefault();
                        focusBox(i + 1);
                    }
                });
            });

            root.addEventListener('paste', (event) => {
                const text = (event.clipboardData?.getData('text') ?? '').replace(/\D/g, '').slice(0, boxes.length);
                if (text === '') {
                    return;
                }
                event.preventDefault();
                boxes.forEach((box, i) => { box.value = text[i] ?? ''; });
                sync();
                focusBox(text.length);
                if (complete()) {
                    send();
                }
            });

            form.addEventListener('submit', (event) => {
                sync();
                if (! complete()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    focusBox(boxes.findIndex((box) => box.value === ''));
                }
            });

            // Back to this page from the browser's cache: the boxes are empty and usable again.
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    boxes.forEach((box) => { box.disabled = false; box.value = ''; });
                    sync();
                    focusBox(0);
                }
            });
        })();
    </script>
@endpush
