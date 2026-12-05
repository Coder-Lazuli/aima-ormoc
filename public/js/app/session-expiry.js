/**
 * Livewire ships a native `confirm()` dialog whenever a request comes back 419
 * (CSRF token mismatch / session expired), which is what staff hit after
 * leaving a Filament panel idle past `SESSION_LIFETIME`, or after signing in or
 * out in another tab (the panels share one session).
 *
 * The dialog is technically accurate but blocking and un-styled, and on the
 * login forms it interrupts a submit the person did nothing wrong on. This
 * intercepts the failure and reloads the page instead, so the fresh document
 * carries a new CSRF token. The reload would otherwise look like nothing
 * happened and leave the form empty, so the page says what happened, and on a
 * login form the email typed is put back (never the password).
 *
 * `preventDefault()` suppresses Livewire's built-in dialog. The sessionStorage
 * guard stops a reload loop: if a 419 follows within seconds of a reload, the
 * session is broken in a way a reload cannot fix, so we stop instead of looping
 * forever. It is a time window, not a flag: a flag left set would make the next,
 * unrelated expiry do nothing at all.
 */
(() => {
    const guardKey = 'aima:session-expired-reload'
    const noticeKey = 'aima:session-expired-notice'
    const emailKey = 'aima:session-expired-email'
    const loopWindowMs = 10000

    const read = (key) => {
        try {
            return window.sessionStorage.getItem(key)
        } catch {
            return null
        }
    }

    const write = (key, value) => {
        try {
            window.sessionStorage.setItem(key, value)
        } catch {
            // Storage blocked: the reload still happens, just without the notice.
        }
    }

    const remove = (key) => {
        try {
            window.sessionStorage.removeItem(key)
        } catch {
            //
        }
    }

    document.addEventListener('livewire:init', () => {
        window.Livewire.hook('request', ({ fail }) => {
            fail(({ status, preventDefault }) => {
                if (status !== 419) {
                    return
                }

                preventDefault()

                const lastReload = Number(read(guardKey))

                if (lastReload && Date.now() - lastReload < loopWindowMs) {
                    return
                }

                write(guardKey, String(Date.now()))
                write(noticeKey, '1')

                const email = document.getElementById('form.email')

                if (email && email.value) {
                    write(emailKey, email.value)
                }

                window.location.reload()
            })
        })
    })

    document.addEventListener('livewire:initialized', () => {
        const email = read(emailKey)
        remove(emailKey)

        if (email) {
            const input = document.getElementById('form.email')

            if (input && ! input.value) {
                input.value = email
                input.dispatchEvent(new Event('input', { bubbles: true }))
            }
        }

        if (! read(noticeKey)) {
            return
        }

        remove(noticeKey)

        setTimeout(() => {
            new window.FilamentNotification()
                .title('Your page expired')
                .body('It was refreshed. Please try again.')
                .warning()
                .send()
        }, 0)
    })
})()
