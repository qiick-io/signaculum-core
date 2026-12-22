import type { ActiveVisit, VisitOptions } from '@inertiajs/core';
import { HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import type {
    StepUpAttempt,
    StepUpTransport,
} from '@/components/step-up-dialog-support';

export type IdentityChallenge = {
    code: 'identity_confirmation_required';
    context: string;
    purpose: string | null;
    typedName: string | null;
};

export type IdentityPrompt = {
    challenge: IdentityChallenge;
    resume: (proof?: string) => void;
    cancel?: () => void;
};

export const identityPromptEvent = 'signaculum:identity-confirmation';

function openIdentityPrompt(prompt: IdentityPrompt): void {
    window.dispatchEvent(
        new CustomEvent(identityPromptEvent, { detail: prompt }),
    );
}

function readChallenge(
    status: number,
    data: unknown,
): IdentityChallenge | null {
    if (status !== 423) {
        return null;
    }

    if (typeof data === 'string') {
        try {
            data = JSON.parse(data) as unknown;
        } catch {
            return null;
        }
    }

    if (
        typeof data !== 'object' ||
        data === null ||
        !('code' in data) ||
        data.code !== 'identity_confirmation_required' ||
        !('context' in data) ||
        typeof data.context !== 'string'
    ) {
        return null;
    }

    return {
        code: data.code,
        context: data.context,
        purpose:
            'purpose' in data && typeof data.purpose === 'string'
                ? data.purpose
                : null,
        typedName:
            'typedName' in data && typeof data.typedName === 'string'
                ? data.typedName
                : null,
    };
}

/** Keep the callbacks for the actual visit so the original form can resume. */
export function installIdentityConfirmation(): void {
    router.on('start', ({ detail: { visit } }) => {
        if (visit.prefetch) {
            return;
        }

        const {
            url,
            id: _id,
            cancelled: _cancelled,
            completed: _completed,
            interrupted: _interrupted,
            ...options
        } = visit as ActiveVisit;
        // The router applies per-visit callbacks after defaults.visitOptions.
        Object.assign(visit, identityConfirmationVisit(url.href, options));
    });
}

function identityConfirmationVisit(
    href: string,
    options: VisitOptions,
): VisitOptions {
    let isConfirming = false;
    let finishCancelledVisit: (() => void) | undefined;

    return {
        onFinish: (visit) => {
            if (isConfirming) {
                finishCancelledVisit = () => options.onFinish?.(visit);
            } else {
                options.onFinish?.(visit);
            }
        },
        onHttpException: (response) => {
            const challenge = readChallenge(response.status, response.data);
            if (!challenge) {
                return options.onHttpException?.(response);
            }

            isConfirming = true;
            openIdentityPrompt({
                challenge,
                cancel: () => finishCancelledVisit?.(),
                resume: (proof) =>
                    router.visit(href, {
                        ...options,
                        headers: {
                            ...options.headers,
                            ...(proof ? { 'X-Step-Up-Proof': proof } : {}),
                        },
                    }),
            });

            return false;
        },
    };
}

/** Resolve a JSON challenge for callers which own their request or WebAuthn ceremony. */
export async function identityProof(
    response: Response,
): Promise<string | undefined | null> {
    const challenge = readChallenge(response.status, await response.json());
    if (!challenge) {
        throw new Error('Identity confirmation is unavailable.');
    }

    return new Promise((resolve) =>
        openIdentityPrompt({
            challenge,
            resume: resolve,
            cancel: () => resolve(null),
        }),
    );
}

/** Bind the component's transport to the pending action in Laravel Access. */
export function identityConfirmationTransport(
    challenge: IdentityChallenge,
): StepUpTransport {
    async function post<Result>(
        endpoint: 'begin' | 'verify',
        data: object,
        signal: AbortSignal,
    ): Promise<Result> {
        const response = await http.getClient().request({
            method: 'post',
            url: '/user/step-up/' + endpoint,
            data: { context: challenge.context, ...data },
            headers: { Accept: 'application/json' },
            signal,
        });

        return JSON.parse(response.data) as Result;
    }

    return {
        methods: async (canUsePasskey, signal) => {
            const response = await post<{
                methods: Awaited<ReturnType<StepUpTransport['methods']>>;
            }>('begin', { can_use_passkey: canUsePasskey }, signal);

            return response.methods;
        },
        begin: (method, typedName, signal) =>
            post<StepUpAttempt>(
                'begin',
                { method, typed_name: typedName },
                signal,
            ),
        verify: (attempt, credentials, signal) =>
            post('verify', { attempt, ...credentials }, signal),
        followProvider: (url) => window.location.assign(url),
        problem: (error) => {
            switch (
                error instanceof HttpResponseError
                    ? error.response.status
                    : undefined
            ) {
                case 401:
                    return 'session-ended';
                case 403:
                    return 'blocked';
                case 419:
                case 423:
                    return 'expired';
                case 429:
                    return 'throttled';
                default:
                    return 'invalid';
            }
        },
    };
}
