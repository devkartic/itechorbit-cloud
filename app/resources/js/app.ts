import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from './layouts/AppLayout.vue';
import AuthLayout from './layouts/AuthLayout.vue';

const pages = import.meta.glob<{ default: DefineComponent }>('./pages/**/*.vue');
void createInertiaApp({
  title: (title) => `${title} | iTechOrbit Cloud`,
  resolve: async (name) => {
    const loader = pages[`./pages/${name}.vue`];
    if (!loader) throw new Error(`Unknown application page: ${name}`);
    const page = (await loader()).default;
    page.layout ??= name.startsWith('auth/') ? AuthLayout : AppLayout;
    return page;
  },
  setup({ el, App, props, plugin }) {
    createApp({ render: () => h(App, props) })
      .use(plugin)
      .mount(el);
  },
  progress: { color: '#b49af6' },
});
