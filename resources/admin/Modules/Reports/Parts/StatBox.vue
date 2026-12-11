<template>
    <component :is="to ? 'router-link' : 'div'" :to="to" class="fs_stat_box" :class="{ fs_stat_box_link: to }">
        <div class="fs_stat_icon">
            <IconPack
                :icon-key="icon"
                :width="20"
                :height="20"
                :fill="computedIconColor"
            />
        </div>
        <div class="fs_stat_content">
            <!-- Capture + prevent: tapping the tip must not follow the box's link -->
            <p class="fs_stat_label">{{ label }}<span v-if="tooltip" @click.capture.prevent><InfoTip :content="tooltip" /></span></p>
            <span class="fs_stat_value">{{ value }}</span>
        </div>
    </component>
</template>

<script type="text/babel">
import IconPack from "@/admin/Components/IconPack.vue";
import InfoTip from "@/admin/Components/InfoTip.vue";

export default {
    name: "StatBox",
    components: {
        InfoTip,
        IconPack
    },
    props: {
        label: {
            type: String,
            required: true
        },
        tooltip: {
            type: String,
            default: ''
        },
        value: {
            type: [String, Number],
            default: 0
        },
        icon: {
            type: String,
            required: true
        },
        iconBg: {
            type: String,
            default: ''
        },
        iconColor: {
            type: String,
            default: ''
        },
        // A route: the box then opens it
        to: {
            type: Object,
            default: null
        }
    },
    computed: {
        computedIconBg() {
            if (this.iconBg) return this.iconBg;
            const computedStyle = getComputedStyle(document.documentElement);
            return computedStyle.getPropertyValue('--fs-state-faded-lighter').trim() || '#f2f5f8';
        },
        computedIconColor() {
            if (this.iconColor) return this.iconColor;
            const computedStyle = getComputedStyle(document.documentElement);
            return computedStyle.getPropertyValue('--fs-stat-icon-color').trim() || '#525866';
        }
    }
};
</script>

