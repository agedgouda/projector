import { useEventListener } from '@vueuse/core';
import axios from 'axios';
import { ref } from 'vue';
import { toast } from 'vue-sonner';

const isEmailFile = (file: File) => /\.(eml|msg)$/i.test(file.name);

/**
 * The message to show when an email upload fails.
 */
export function emailUploadError(error: unknown): string {
    if (axios.isAxiosError(error)) {
        if (error.response?.status === 413) {
            return 'This email is too large to upload.';
        }
        const data = error.response?.data;
        if (data?.upgrade_required) {
            return 'Your plan has reached its AI limit.';
        }
        return (
            data?.errors?.file?.[0] ??
            data?.message ??
            'Could not upload this email.'
        );
    }
    return 'Could not upload this email.';
}

/**
 * Lets an element accept emails dropped from outside the browser. Drags that start inside the
 * page (Kanban cards, links) are left alone.
 */
export function useEmailDrop(
    onEmails: (files: File[]) => void,
    enabled: () => boolean = () => true,
) {
    const isDraggingEmail = ref(false);
    let startedInPage = false;

    useEventListener(window, 'dragstart', () => (startedInPage = true));
    useEventListener(window, ['dragend', 'drop'], () => {
        startedInPage = false;
        isDraggingEmail.value = false;
    });

    const accepts = (event: DragEvent) => {
        const types = Array.from(event.dataTransfer?.types ?? []);
        return (
            enabled() &&
            !startedInPage &&
            (types.includes('Files') || types.includes('text/uri-list'))
        );
    };

    const acceptFiles = (files: File[]) => {
        const emails = files.filter(isEmailFile);
        if (emails.length < files.length) {
            toast.error('Only .eml and .msg email files are supported.');
        }
        if (emails.length > 0) onEmails(emails);
    };

    const onDragover = (event: DragEvent) => {
        if (!accepts(event)) return;
        event.preventDefault();
        event.dataTransfer!.dropEffect = 'copy';
        isDraggingEmail.value = true;
    };

    const onDragleave = (event: DragEvent) => {
        const zone = event.currentTarget as HTMLElement;
        if (!zone.contains(event.relatedTarget as Node | null)) {
            isDraggingEmail.value = false;
        }
    };

    const onDrop = (event: DragEvent) => {
        if (!accepts(event)) return;
        event.preventDefault();
        isDraggingEmail.value = false;

        const files = Array.from(event.dataTransfer?.files ?? []);
        if (files.length > 0) {
            acceptFiles(files);
            return;
        }

        // Apple Mail can hand the browser a message: link with no file behind it, which can't
        // be read from here.
        if (/^message:/im.test(event.dataTransfer!.getData('text/uri-list'))) {
            toast.error('Apple Mail sent a link instead of the email.', {
                description:
                    'Drag the email to your Desktop first, then drop that .eml file here.',
            });
        } else {
            // The new Outlook for Windows doesn't hand the browser a file either.
            toast.error('Your email app did not send the email itself.', {
                description:
                    'Drag the email to your Desktop first, then drop that file here.',
            });
        }
    };

    const chooseEmails = () => {
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = '.eml,.msg';
        input.multiple = true;
        input.onchange = () => acceptFiles(Array.from(input.files ?? []));
        input.click();
    };

    return {
        isDraggingEmail,
        chooseEmails,
        emailDropHandlers: {
            dragover: onDragover,
            dragleave: onDragleave,
            drop: onDrop,
        },
    };
}
