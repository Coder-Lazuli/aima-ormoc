import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { watchPublicNavigation, type PublicNavigationState } from '@/lib/public-navigation-feedback';
import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { SHELL_WIDTH } from './Section';

export default function NavigationFeedback() {
    const [state, setState] = useState<PublicNavigationState>({ pending: false, slow: false, notice: null });
    const controller = useRef<ReturnType<typeof watchPublicNavigation> | null>(null);

    useEffect(() => {
        controller.current = watchPublicNavigation(setState);
        return () => controller.current?.dispose();
    }, []);

    if (!state.notice && !state.slow) {
        return null;
    }
    const hasError = state.notice !== null && state.notice.isError !== false;

    return (
        <div className="bg-background fixed inset-x-0 top-18.75 z-40 py-3" data-public-navigation-feedback>
            <div className={SHELL_WIDTH}>
                <Alert role={hasError ? 'alert' : 'status'} variant={hasError ? 'destructive' : 'default'}>
                    <AlertTitle>{state.notice?.title ?? 'Still loading the page'}</AlertTitle>
                    <AlertDescription>
                        <p>{state.notice?.description ?? 'This is taking longer than usual. You can keep reading while we wait, or stop loading.'}</p>
                    </AlertDescription>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {state.pending ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => controller.current?.cancel()}>
                                Stop loading
                            </Button>
                        ) : (
                            <>
                                {state.notice?.canRetry && (
                                    <Button type="button" size="sm" onClick={() => controller.current?.retry()}>
                                        Try again
                                    </Button>
                                )}
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={route('facilities.index')}>Find a donation location</Link>
                                </Button>
                                <Button type="button" variant="ghost" size="sm" onClick={() => controller.current?.dismiss()}>
                                    Dismiss
                                </Button>
                            </>
                        )}
                    </div>
                </Alert>
            </div>
        </div>
    );
}
