import {
    login,
    loginOptions,
    registrationOptions,
    store,
} from '@/routes/passkey';
import axios, { isAxiosError } from 'axios';

type JsonCredentialDescriptor = {
    id: string;
    type: PublicKeyCredentialType;
    transports?: AuthenticatorTransport[];
};

type JsonCreationOptions = Omit<
    PublicKeyCredentialCreationOptions,
    'challenge' | 'user' | 'excludeCredentials'
> & {
    challenge: string;
    user: { id: string; name: string; displayName: string };
    excludeCredentials?: JsonCredentialDescriptor[];
};

type JsonRequestOptions = Omit<
    PublicKeyCredentialRequestOptions,
    'challenge' | 'allowCredentials'
> & {
    challenge: string;
    allowCredentials?: JsonCredentialDescriptor[];
};

/** Thrown when the user dismisses the browser's passkey prompt. */
export class PasskeyCancelledError extends Error {}

export function passkeysSupported(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.PublicKeyCredential !== undefined &&
        typeof navigator.credentials?.create === 'function'
    );
}

function base64UrlToBuffer(value: string): ArrayBuffer {
    const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
    const padded = base64.padEnd(
        base64.length + ((4 - (base64.length % 4)) % 4),
        '=',
    );
    const binary = atob(padded);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes.buffer;
}

function bufferToBase64Url(buffer: ArrayBuffer): string {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (const byte of bytes) {
        binary += String.fromCharCode(byte);
    }
    return btoa(binary)
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');
}

function toDescriptor(
    descriptor: JsonCredentialDescriptor,
): PublicKeyCredentialDescriptor {
    return { ...descriptor, id: base64UrlToBuffer(descriptor.id) };
}

function serializeCredential(
    credential: PublicKeyCredential,
): Record<string, unknown> {
    const response = credential.response;
    const serializedResponse: Record<string, unknown> = {
        clientDataJSON: bufferToBase64Url(response.clientDataJSON),
    };

    if (response instanceof AuthenticatorAttestationResponse) {
        serializedResponse.attestationObject = bufferToBase64Url(
            response.attestationObject,
        );
        serializedResponse.transports =
            typeof response.getTransports === 'function'
                ? response.getTransports()
                : [];
    } else if (response instanceof AuthenticatorAssertionResponse) {
        serializedResponse.authenticatorData = bufferToBase64Url(
            response.authenticatorData,
        );
        serializedResponse.signature = bufferToBase64Url(response.signature);
        if (response.userHandle) {
            serializedResponse.userHandle = bufferToBase64Url(
                response.userHandle,
            );
        }
    }

    return {
        id: credential.id,
        rawId: bufferToBase64Url(credential.rawId),
        type: credential.type,
        authenticatorAttachment: credential.authenticatorAttachment ?? null,
        clientExtensionResults: credential.getClientExtensionResults(),
        response: serializedResponse,
    };
}

function rethrowBrowserError(error: unknown): never {
    if (
        error instanceof DOMException &&
        (error.name === 'NotAllowedError' || error.name === 'AbortError')
    ) {
        throw new PasskeyCancelledError(error.message);
    }
    throw error;
}

/** Pulls the first validation/throttle message out of a failed passkey request. */
export function passkeyErrorMessage(error: unknown): string {
    if (isAxiosError(error)) {
        const errors = error.response?.data?.errors as
            Record<string, string[]> | undefined;
        const first = errors ? Object.values(errors)[0]?.[0] : undefined;
        if (first) {
            return first;
        }
        if (error.response?.status === 429) {
            return 'Too many attempts. Please wait a minute and try again.';
        }
        if (error.response?.data?.message) {
            return String(error.response.data.message);
        }
    }
    if (error instanceof DOMException && error.name === 'InvalidStateError') {
        return 'This device already has a passkey for your account.';
    }
    return 'Passkey request failed. Please try again.';
}

/** Runs the WebAuthn login ceremony and returns the URL to send the user to. */
export async function loginWithPasskey(remember: boolean): Promise<string> {
    await axios.get('/sanctum/csrf-cookie');

    const { data } = await axios.get<{ options: JsonRequestOptions }>(
        loginOptions.url(),
    );

    const credential = (await navigator.credentials
        .get({
            publicKey: {
                ...data.options,
                challenge: base64UrlToBuffer(data.options.challenge),
                allowCredentials:
                    data.options.allowCredentials?.map(toDescriptor),
            },
        })
        .catch(rethrowBrowserError)) as PublicKeyCredential | null;

    if (!credential) {
        throw new PasskeyCancelledError();
    }

    const response = await axios.post<{ redirect: string }>(
        login.url(),
        { credential: serializeCredential(credential), remember },
        { headers: { Accept: 'application/json' } },
    );

    return response.data.redirect;
}

/** Runs the WebAuthn registration ceremony and stores the new passkey. */
export async function registerPasskey(name: string): Promise<void> {
    const { data } = await axios.get<{ options: JsonCreationOptions }>(
        registrationOptions.url(),
    );

    const credential = (await navigator.credentials
        .create({
            publicKey: {
                ...data.options,
                challenge: base64UrlToBuffer(data.options.challenge),
                user: {
                    ...data.options.user,
                    id: base64UrlToBuffer(data.options.user.id),
                },
                excludeCredentials:
                    data.options.excludeCredentials?.map(toDescriptor),
            },
        })
        .catch(rethrowBrowserError)) as PublicKeyCredential | null;

    if (!credential) {
        throw new PasskeyCancelledError();
    }

    await axios.post(
        store.url(),
        { name, credential: serializeCredential(credential) },
        { headers: { Accept: 'application/json' } },
    );
}
