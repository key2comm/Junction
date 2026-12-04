import { createInertiaApp } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import ServerSettingsLayout from '@/layouts/settings/ServerLayout.vue';
import { initializeFlashToast } from '@/lib/flashToast';

const appName = import.meta.env.VITE_APP_NAME || 'Junction';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            // The backup server's page (high availability) stands alone too: nothing else works there.
            case name.startsWith('auth/') || name.startsWith('ha/'):
                return AuthLayout;
            // The signed-in user's own account (user menu → My account) vs server
            // settings (top menu → Settings: every other settings page).
            case ['settings/Profile', 'settings/Security', 'settings/Appearance'].includes(name):
                return [AppLayout, SettingsLayout];
            case name.startsWith('settings/'):
                return [AppLayout, ServerSettingsLayout];
            default:
                return AppLayout;
        }
    },
    withApp: (app) => {
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();
