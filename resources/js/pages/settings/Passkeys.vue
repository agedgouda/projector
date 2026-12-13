<script setup lang="ts">
import ConfirmDeleteModal from '@/components/ConfirmDeleteModal.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirmDelete } from '@/composables/useConfirmDelete';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import {
    PasskeyCancelledError,
    passkeyErrorMessage,
    passkeysSupported,
    registerPasskey,
} from '@/lib/passkeys';
import { formatTimestampMdy } from '@/lib/utils';
import { destroy } from '@/routes/passkey';
import { index } from '@/routes/passkeys';
import { BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { KeyRound, Plus, Trash2 } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';

interface PasskeyRow {
    id: number;
    name: string;
    authenticator: string | null;
    created_at: string | null;
    last_used_at: string | null;
}

defineProps<{
    passkeys: PasskeyRow[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Passkeys',
        href: index.url(),
    },
];

const canUsePasskeys = ref(true);
const passkeyName = ref('');
const registering = ref(false);
const registerError = ref<string | null>(null);

onMounted(() => {
    canUsePasskeys.value = passkeysSupported();
});

const addPasskey = async () => {
    registering.value = true;
    registerError.value = null;

    try {
        await registerPasskey(passkeyName.value.trim());
        passkeyName.value = '';
        toast.success('Passkey added');
        router.reload({ only: ['passkeys'] });
    } catch (error) {
        if (!(error instanceof PasskeyCancelledError)) {
            registerError.value = passkeyErrorMessage(error);
        }
    } finally {
        registering.value = false;
    }
};

const {
    isModalOpen,
    itemToDelete,
    deleteForm,
    openModal,
    closeModal,
    executeDelete,
} = useConfirmDelete<number>();

const handleDelete = () => {
    if (!itemToDelete.value) return;

    executeDelete(destroy.url(itemToDelete.value.id), {
        onSuccess: () => toast.success('Passkey removed'),
    });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Passkeys" />
        <SettingsLayout>
            <div class="space-y-6">
                <HeadingSmall
                    title="Passkeys"
                    description="Log in with Face ID, Touch ID, Windows Hello, or a security key instead of your password"
                />

                <p v-if="!canUsePasskeys" class="text-sm text-muted-foreground">
                    This browser doesn't support passkeys.
                </p>

                <form
                    v-else
                    class="grid max-w-md gap-2"
                    @submit.prevent="addPasskey"
                >
                    <Label for="passkey-name">Passkey name</Label>
                    <div class="flex gap-2">
                        <Input
                            id="passkey-name"
                            v-model="passkeyName"
                            required
                            maxlength="255"
                            placeholder="e.g. Work MacBook"
                        />
                        <Button
                            type="submit"
                            :disabled="registering || !passkeyName.trim()"
                            data-test="add-passkey-button"
                        >
                            <Spinner v-if="registering" />
                            <Plus v-else />
                            Add passkey
                        </Button>
                    </div>
                    <InputError :message="registerError ?? undefined" />
                </form>

                <p
                    v-if="passkeys.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    You haven't added any passkeys yet.
                </p>

                <ul v-else class="divide-y rounded-md border">
                    <li
                        v-for="passkey in passkeys"
                        :key="passkey.id"
                        class="flex items-center gap-3 px-4 py-3"
                    >
                        <KeyRound
                            class="h-4 w-4 shrink-0 text-muted-foreground"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-sm font-medium">
                                {{ passkey.name }}
                            </div>
                            <div class="text-xs text-muted-foreground">
                                <span v-if="passkey.authenticator">
                                    {{ passkey.authenticator }} ·
                                </span>
                                Added
                                {{ formatTimestampMdy(passkey.created_at) }}
                                <template v-if="passkey.last_used_at">
                                    · Last used
                                    {{
                                        formatTimestampMdy(passkey.last_used_at)
                                    }}
                                </template>
                            </div>
                        </div>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="`Remove ${passkey.name}`"
                            @click="
                                openModal({
                                    id: passkey.id,
                                    name: passkey.name,
                                })
                            "
                        >
                            <Trash2 class="h-4 w-4" />
                        </Button>
                    </li>
                </ul>
            </div>

            <ConfirmDeleteModal
                :open="isModalOpen"
                title="Remove passkey"
                :description="`Remove '${itemToDelete?.name}'? You won't be able to log in with it anymore.`"
                confirm-label="Remove"
                :loading="deleteForm.processing"
                @confirm="handleDelete"
                @close="closeModal"
            />
        </SettingsLayout>
    </AppLayout>
</template>
