<template>
    <div class="fs_dashboard_statistics">
        <div v-if="loading && !Object.keys(stats || {}).length" class="fs_stats_grid" aria-busy="true">
            <div v-for="n in 6" :key="n" class="fs_stat_card">
                <el-skeleton animated style="width: 100%;">
                    <template #template>
                        <el-skeleton-item variant="rect" style="width: 32px; height: 32px; border-radius: 8px;" />
                        <el-skeleton-item variant="text" style="width: 60%; margin-top: 16px;" />
                        <el-skeleton-item variant="h3" style="width: 40%; margin-top: 8px;" />
                    </template>
                </el-skeleton>
            </div>
        </div>
        <div v-else class="fs_stats_grid">
            <component
                v-for="(stat, statKey) in stats"
                :key="statKey"
                :is="statLink(statKey) ? 'router-link' : 'div'"
                :to="statLink(statKey)"
                class="fs_stat_card"
                :class="{ fs_stat_card_link: statLink(statKey) }"
            >
                <div class="fs_stat_icon" :class="getToneClass(statKey)">
                    <IconPack :iconKey="getIconKey(statKey)" :width="20" :height="20" />
                </div>
                <div class="fs_stat_content">
                    <p class="fs_stat_label">
                        <span class="fs_stat_label_text">{{ stat.title }}</span>
                        <!-- Capture + prevent: tapping the tip must not follow the tile's link -->
                        <span v-if="statTooltip(statKey)" class="fs_stat_tip" @click.capture.prevent>
                            <InfoTip :content="statTooltip(statKey)" />
                        </span>
                    </p>
                    <p class="fs_stat_number">{{ stat.count }}</p>
                </div>
            </component>
        </div>
    </div>
</template>

<script>
import IconPack from "@/admin/Components/IconPack.vue"
import InfoTip from "@/admin/Components/InfoTip.vue"

// Icon and colour tone per stat key; unknown keys get the default icon and a neutral tile
const STAT_STYLES = {
    'new_tickets': { icon: 'new_tickets', tone: 'blue' },
    'open_tickets': { icon: 'open_tickets', tone: 'orange' },
    'active_tickets': { icon: 'open_tickets', tone: 'orange' },
    'closed_tickets': { icon: 'closed_tickets', tone: 'purple' },
    'active_agents': { icon: 'active_agents' },
    'responses': { icon: 'responses', tone: 'pink' },
    'interactions': { icon: 'interactions', tone: 'sky' },
    'unassigned_tickets': { icon: 'unassigned_tickets', tone: 'red' }
}

// Ticket list filters each tile opens; tiles not listed (replies) stay plain
const STAT_FILTERS = {
    'new_tickets': { status_type: 'new', mine: true },
    'active_tickets': { status_type: 'active', mine: true },
    'closed_tickets': { status_type: 'closed', mine: true },
    'unassigned_tickets': { status_type: 'open', agent_id: 'unassigned' }
}

export default {
    name: 'DashboardStatistics',
    components: {
        IconPack,
        InfoTip
    },
    props: {
        stats: {
            type: Object,
            default: () => ({})
        },
        loading: {
            type: Boolean,
            default: false
        }
    },
    methods: {
        // Says which tiles count right now and which count today only
        statTooltip(statKey) {
            const tooltips = {
                new_tickets: this.$t('Your tickets with the New status right now.'),
                active_tickets: this.$t('Your tickets with the Active status right now.'),
                closed_tickets: this.$t('Your tickets closed today.'),
                responses: this.$t('Replies you sent today.'),
                interactions: this.$t('Tickets you replied to today.'),
                unassigned_tickets: this.$t('Open tickets with no agent assigned.')
            }
            return tooltips[statKey] || ''
        },
        statLink(statKey) {
            const filter = STAT_FILTERS[statKey]
            if (!filter) {
                return null
            }
            return {
                name: 'tickets',
                query: {
                    filter_type: 'simple',
                    status_type: filter.status_type,
                    agent_id: filter.mine ? this.appVars.me.id : filter.agent_id
                }
            }
        },
        getIconKey(statKey) {
            const style = STAT_STYLES[statKey]
            return style ? style.icon : 'new_tickets'
        },
        getToneClass(statKey) {
            const style = STAT_STYLES[statKey]
            return style && style.tone ? 'fs_stat_icon--' + style.tone : ''
        }
    }
}
</script>
