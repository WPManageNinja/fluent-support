<template>
    <div class="fframe_app">
        <div class="fs_main_navbar">
            <div class="menu_logo_holder">
                <a :href="nav.base_url">
                    <img :src="nav.logo" alt="Logo" />
                </a>
            </div>

            <div class="fs_nav_container">
                <ul class="fs_nav_menu">
                    <template v-for="item in nav.primary_items" :key="item.key">
                        <li v-if="item.children && item.children.length" :data-key="item.key" :class="'fs_nav_item fs_item_' + item.key + ' fs_has_dropdown'">
                            <button class="fs_nav_link fs_dropdown_trigger" type="button">
                                {{ item.label }}
                                <span class="fs_dropdown_arrow">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none">
                                        <path d="M5 7.5L10 12.5L15 7.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </span>
                            </button>
                            <ul class="fs_dropdown_menu">
                                <li v-for="child in item.children" :key="child.key" :data-key="child.key" :class="'fs_dropdown_item fs_item_' + child.key">
                                    <a class="fs_dropdown_link" :href="child.permalink">{{ child.label }}</a>
                                </li>
                            </ul>
                        </li>
                        <li v-else :data-key="item.key" :class="'fs_nav_item fs_item_' + item.key">
                            <a class="fs_nav_link" :href="item.permalink">{{ item.label }}</a>
                        </li>
                    </template>
                </ul>

                <ul class="fs_nav_menu fs_secondary_menu">
                    <fs-notifications-pop></fs-notifications-pop>
                    <li class="fs_nav_item fs_item_color_mode">
                        <color-mode></color-mode>
                    </li>
                    <li v-for="item in nav.secondary_items" :key="item.key" :data-key="item.key" :class="'fs_nav_item fs_item_' + item.key">
                        <a :data-key="item.key" :class="'fs_nav_right_item fs_item_' + item.key" :href="item.permalink">
                            <template v-if="item.key === 'settings'">
                                <gear-icon />
                                <span class="screen-reader-text">{{ $t('Settings') }}</span>
                            </template>
                            <template v-else>{{ item.label }}</template>
                        </a>
                    </li>
                </ul>
            </div>

            <ul class="fs_nav_menu fs_secondary_menu fs_mobile_secondary_menu">
                <fs-notifications-pop></fs-notifications-pop>
                <li class="fs_nav_item fs_item_color_mode">
                    <color-mode></color-mode>
                </li>
                <li v-for="item in nav.secondary_items" :key="item.key" :data-key="item.key" :class="'fs_nav_item fs_item_' + item.key">
                    <a :data-key="item.key" :class="'fs_nav_right_item fs_item_' + item.key" :href="item.permalink">
                        <template v-if="item.key === 'settings'">
                                <gear-icon />
                                <span class="screen-reader-text">{{ $t('Settings') }}</span>
                            </template>
                        <template v-else-if="item.key === 'upgrade_to_pro'">
                            <img :src="nav.upgrade_logo" alt="Settings" width="20" height="20" />
                            {{ item.label }}
                        </template>
                        <template v-else>{{ item.label }}</template>
                    </a>
                </li>
            </ul>

            <div class="fs_mobile_menu_container">
                <div class="fs_offcanvas_menu_overlay" data-fs-offcanvas-menu-overlay></div>

                <div class="fs_menu_toggle_button" data-fs-menu-toggle>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none">
                        <path d="M8.3335 4.16602L16.6668 4.16602" stroke="currentColor" stroke-width="1.5"
                              stroke-linecap="round" stroke-linejoin="round"></path>
                        <path d="M3.3335 10L16.6668 10" stroke="currentColor" stroke-width="1.5"
                              stroke-linecap="round" stroke-linejoin="round"></path>
                        <path d="M3.3335 15.832L11.6668 15.832" stroke="currentColor" stroke-width="1.5"
                              stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </div>

                <div class="fs_offcanvas_menu" data-fs-offcanvas-menu>
                    <div class="fs_offcanvas_menu_content">
                        <button class="fs_offcanvas_menu_close" data-fs-offcanvas-menu-close>
                            <span class="icon">
                                <svg class="cross" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M15.8337 4.1665L4.16699 15.8332M4.16699 4.1665L15.8337 15.8332"
                                          stroke="currentColor" stroke-width="1.5" stroke-linecap="round"
                                          stroke-linejoin="round"></path>
                                </svg>
                            </span>
                        </button>
                        <div class="fs_offcanvas_menu_list">
                            <div v-for="link in offcanvasItems" :key="link.key" class="fs_offcanvas_menu_item">
                                <div class="fs_offcanvas_menu_label">
                                    <a :href="link.permalink">{{ link.label }}</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="fframe_body">
        <router-view></router-view>
    </div>
</template>

<script>
import GearIcon from '@/admin/Components/Icons/Gear.vue';

// The app root. Its template is compiled at build time, so nothing printed on the page is ever compiled as a template.
export default {
    name: 'FluentSupportApplication',
    components: { GearIcon },
    computed: {
        nav() {
            return this.appVars.nav || { primary_items: [], secondary_items: [] };
        },
        // The mobile menu lists dropdown children in place of their parent.
        offcanvasItems() {
            return this.nav.primary_items.flatMap(item => (item.children && item.children.length) ? item.children : [item]);
        }
    }
};
</script>
