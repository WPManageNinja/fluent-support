<template>
    <div v-if="!loading" class="fs_personal_performance_box">
        <div class="fs_personal_performance_header">
            <div class="fs_personal_performance_title">
                {{ $t('My Performance') }}
            </div>
        </div>
        <div class="fs_personal_performance_body">
            <div class="fs_personal_performance_list">
                <div class="fs_personal_performance_item">
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="interactions" 
                            :width="20" 
                            :height="20"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Interactions') }}<InfoTip :content="$t('Different tickets you replied to in the date range.')" /></span>
                    </div>
                    <span class="fs_personal_performance_value">{{ stats?.interactions || 0 }}</span>
                </div>
                <!-- Opens the tickets this counts: mine, open, waiting for a reply -->
                <component
                    :is="waitingLink ? 'router-link' : 'div'"
                    :to="waitingLink"
                    class="fs_personal_performance_item"
                    :class="{ fs_personal_performance_link: waitingLink }"
                >
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="waiting_tickets" 
                            :width="15" 
                            :height="15"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Waiting Tickets') }}<span @click.capture.prevent><InfoTip :content="$t('Your open tickets where the customer sent the last reply. The date range does not change this number.')" /></span></span>
                    </div>
                    <span class="fs_personal_performance_value" :class="{ fs_personal_performance_value_link: waitingLink }">
                        {{ stats?.waiting_tickets || 0 }}<ChevronRight v-if="waitingLink" class="fs_personal_performance_arrow" />
                    </span>
                </component>
                <div class="fs_personal_performance_item">
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="average_waiting" 
                            :width="12" 
                            :height="12"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Average Waiting') }}<InfoTip :content="$t('Average time those tickets have been waiting so far. The date range does not change this number.')" /></span>
                    </div>
                    <span class="fs_personal_performance_value">{{ stats?.average_waiting || 0 }}</span>
                </div>
                <div class="fs_personal_performance_item">
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="max_waiting" 
                            :width="13" 
                            :height="13"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Max Waiting') }}<InfoTip :content="$t('Longest time one of those tickets has been waiting so far. The date range does not change this number.')" /></span>
                    </div>
                    <span class="fs_personal_performance_value">{{ stats?.max_waiting || 0 }}</span>
                </div>
                <div v-if="has_pro && appVars.agent_feedback_rating === 'yes'" class="fs_personal_performance_item">
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="like" 
                            :width="20" 
                            :height="20"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Liked') }}</span>
                    </div>
                    <span class="fs_personal_performance_value">{{ stats?.likes || 0 }}</span>
                </div>
                <div v-if="has_pro && appVars.agent_feedback_rating === 'yes'" class="fs_personal_performance_item">
                    <div class="fs_personal_performance_icon_label">
                        <IconPack 
                            icon-key="dislike" 
                            :width="20" 
                            :height="20"
                            :fill="iconColor"
                            class="fs_personal_performance_icon"
                        />
                        <span class="fs_personal_performance_label">{{ $t('Disliked') }}</span>
                    </div>
                    <span class="fs_personal_performance_value">{{ stats?.dislikes || 0 }}</span>
                </div>
            </div>
        </div>
    </div>
    <div v-else class="fs_personal_performance_box" aria-busy="true">
        <div class="fs_personal_performance_header">
            <div class="fs_personal_performance_title">
                {{ $t('My Performance') }}
            </div>
        </div>
        <div class="fs_personal_performance_body">
            <div class="fs_personal_performance_list">
                <el-skeleton v-for="n in 4" :key="n" animated>
                    <template #template>
                        <div class="fs_personal_performance_item">
                            <div class="fs_personal_performance_icon_label" style="flex: 1;">
                                <el-skeleton-item variant="circle" style="width: 20px; height: 20px; flex-shrink: 0;" />
                                <el-skeleton-item variant="text" style="width: 40%;" />
                            </div>
                            <el-skeleton-item variant="text" style="width: 40px;" />
                        </div>
                    </template>
                </el-skeleton>
            </div>
        </div>
    </div>
</template>

<script type="text/babel">
import IconPack from "@/admin/Components/IconPack.vue";
import ChevronRight from "@/admin/Components/Icons/ChevronRight.vue";
import InfoTip from "@/admin/Components/InfoTip.vue";

export default {
    name: "MyPerformanceReport",
    components: {
        InfoTip,
        IconPack,
        ChevronRight
    },
    props: {
        reports: {
            type: Array,
            default: () => []
        },
        loading: {
            type: Boolean,
            default: false
        }
    },

    data() {
        return {

        };
    },

    computed: {
        waitingLink() {
            const agentId = this.reports && this.reports[0] && this.reports[0].id;
            if (!agentId) {
                return null;
            }
            return {
                name: 'tickets',
                query: { filter_type: 'simple', status_type: 'open', waiting_for_reply: 'yes', agent_id: agentId }
            };
        },
        iconColor() {
            const computedStyle = getComputedStyle(document.documentElement);
            return computedStyle.getPropertyValue('--fs-stat-icon-color').trim() || '#525866';
        },
        stats() {
            if (!this.reports || this.reports.length === 0) {
                return null;
            }
            // For personal view, get the first (and likely only) report
            const report = this.reports[0];
            if (report && report.active_stat) {
                return {
                    interactions: report.stats?.interactions || 0,
                    waiting_tickets: report.active_stat.waiting_tickets || 0,
                    average_waiting: report.active_stat.average_waiting || 0,
                    max_waiting: report.active_stat.max_waiting || 0,
                    likes: report.stats?.likes || 0,
                    dislikes: report.stats?.dislikes || 0,
                };
            }
            return {
                interactions: report?.stats?.interactions || 0,
                waiting_tickets: 0,
                average_waiting: 0,
                max_waiting: 0,
                likes: report?.stats?.likes || 0,
                dislikes: report?.stats?.dislikes || 0,
            };
        },

    }
};
</script>

