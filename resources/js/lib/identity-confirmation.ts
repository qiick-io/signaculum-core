import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import type { StepUpTransport } from '@/components/step-up-dialog-support';
import { csrfHeaders } from '@/lib/notifications-api';

export type IdentityChallenge = {
    code: 'identity_confirmation_required';
    context: string;
    purpose: string | null;
    typedName: string | null;
};

export type IdentityPrompt = {
    challenge: IdentityChallenge;
    resume: (proof?: string) => void;
};

export const identityPromptEvent = 'signaculum:identity-confirmation';

/** Leave form state in place while the shared dialog answers a server challenge. */
export function identityConfirmationVisit(
    href: string,
    options: VisitOptions,
): VisitOptions {
    return {
        onHttpException: (response) => {
            const challenge = response.data;

            if (
                response.status !== 423 ||
                typeof challenge !== 'object' ||
                challenge.code !== 'identity_confirmation_required' ||
                typeof challenge.context !== 'string'
            ) {
                return options.onHttpException?.(response);
            }

            window.dispatchEvent(
                new CustomEvent<IdentityPrompt>(identityPromptEvent, {
                    detail: {
                        challenge: {
                            code: 'identity_confirmation_required',
                            context: challenge.context,
                            purpose:
                                typeof challenge.purpose === 'string'
                                    ? challenge.purpose
                                    : null,
                            typedName:
                                typeof challenge.typedName === 'string'
                                    ? challenge.typedName
                                    : null,
                        },
                        resume: (proof) => {
                            router.visit(href, {
                                ...options,
                                headers: {
                                    ...options.headers,
                                    ...(proof
                                        ? { 'X-Step-Up-Proof': proof }
                                        : {}),
                                },
                            });
                        },
                    },
                }),
            );

            return false;
        },
    };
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
        const response = await fetch(`/user/step-up/${endpoint}`, {
            method: 'POST',
            signal,
            headers: {
                ...csrfHeaders(),
                Accept: 'application/json',
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({ context: challenge.context, ...data }),
        });

        if (!response.ok) {
            throw response.status;
        }

        return (await response.json()) as Result;
    }

    return {
        methods: async (canUsePasskey, signal) => {
            const response = await post<{
                methods: Awaited<ReturnType<StepUpTransport['methods']>>;
            }>('begin', { can_use_passkey: canUsePasskey }, signal);

            return response.methods;
        },
        begin: (method, typedName, signal) =>
            post('begin', { method, typed_name: typedName }, signal),
        verify: (attempt, credentials, signal) =>
            post('verify', { attempt, ...credentials }, signal),
        followProvider: (url) => window.location.assign(url),
        problem: (error) => {
            switch (error) {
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
