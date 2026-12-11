<template>
    <div class="fs_ticket_overview_page">
        <!-- Header -->
        <div class="fs_ticket_overview_header">
            <div class="fs_ticket_overview_header_row">
                <h3 class="fs_page_title">{{ $t("Ticket Overview") }}</h3>
                <LiveSnapshotSelector
                    v-if="has_pro"
                    v-model="liveMode"
                    v-model:selected-snapshot="selectedSnapshot"
                    report-type="ticket_overview"
                    @change="handleLiveSnapshotChange"
                />
            </div>
            <div v-if="has_pro" class="fs_ticket_overview_header_row fs_ticket_overview_toolbar">
                <div class="fs_toolbar_left">
                    <el-dropdown trigger="click" :disabled="isSnapshotMode" @command="handleProductChange">
                        <button class="fs_pill_dropdown_btn" :disabled="isSnapshotMode">
                            <IconPack icon-key="shopping_bag_line" :width="20" :height="20" />
                            {{ selectedProductLabel }}
                            <el-icon class="fs_dropdown_arrow"><ArrowDown /></el-icon>
                        </button>
                        <template #dropdown>
                            <el-dropdown-menu class="fs_global_dropdown">
                                <el-dropdown-item
                                    v-for="product in productOptions"
                                    :key="product.id"
                                    :command="product.id"
                                >
                                    {{ product.name }}
                                </el-dropdown-item>
                            </el-dropdown-menu>
                        </template>
                    </el-dropdown>

                    <div class="fs_date_button_group">
                        <div class="fs_date_button_group_item fs_date_picker_wrapper">
                            <div class="fs_date_display">
                                <IconPack icon-key="calendar" :width="20" :height="20" class="fs_calendar_icon" />
                                <span v-if="formattedDateRange" class="fs_date_text">{{ formattedDateRange }}</span>
                                <span v-else class="fs_date_placeholder">{{ $t('Select date range') }}</span>
                            </div>
                            <el-date-picker
                                v-model="localDateRange"
                                type="daterange"
                                :editable="false"
                                :disabled="isSnapshotMode"
                                @change="handleDateChange"
                                range-separator="To"
                                :disabled-date="disabledDate"
                                value-format="YYYY-MM-DD"
                                :start-placeholder="$t('Start date')"
                                :end-placeholder="$t('End date')"
                                :shortcuts="shortcuts"
                                class="fs_date_range_picker"
                            />
                        </div>
                    </div>
                </div>
            </div>

            <SnapshotBanner
                v-if="liveMode === 'snapshot' && selectedSnapshot"
                :snapshot="selectedSnapshot"
                @back="handleLiveSnapshotChange({ mode: 'live', snapshot: null })"
            />
        </div>

        <!-- Main Content -->
        <div v-if="has_pro" class="fs_ticket_overview_content" v-loading="loading">
            <div class="fs_page_error" v-if="fetchError">
                <p>{{ $t("Couldn't load this data.") }}</p>
                <el-button size="small" @click="retryFetch">{{ $t("Retry") }}</el-button>
            </div>
            <div class="fs_ticket_overview_columns" v-else>
                <!-- Main Column -->
                <div class="fs_ticket_overview_col_main">
                    <!-- Current Support Workload -->
                    <div class="fs_overview_section">
                        <div class="fs_section_header">
                            <h4 class="fs_section_title">{{ $t("Current Support Workload") }}</h4>
                            <span class="fs_attention_badge" v-if="stats.needsAttention">
                                <IconPack icon-key="alert_fill" :width="16" :height="16" />
                                {{ $t("Needs Attention") }}
                            </span>
                        </div>
                        <div class="fs_section_body">
                            <div class="fs_workload_cards_row">
                                <div class="fs_workload_card">
                                    <span class="fs_workload_card_icon fs_workload_card_icon--error">
                                        <IconPack icon-key="clock" :width="20" :height="20" />
                                    </span>
                                    <div class="fs_workload_card_text">
                                        <p class="fs_stat_label">{{ $t("Tickets Awaiting Reply") }}<InfoTip :content="$t('Open tickets where the customer sent the last reply. The date range does not change this number.')" /></p>
                                        <span class="fs_stat_value">{{ formatStatValue(stats.awaitingReply) }}</span>
                                    </div>
                                </div>
                                <div class="fs_workload_divider"></div>
                                <div class="fs_workload_card">
                                    <span class="fs_workload_card_icon fs_workload_card_icon--warning">
                                        <IconPack icon-key="user_unfollow_line" :width="20" :height="20" />
                                    </span>
                                    <div class="fs_workload_card_text">
                                        <p class="fs_stat_label">{{ $t("Unassigned Tickets") }}<InfoTip :content="$t('Open tickets with no agent assigned. The date range does not change this number.')" /></p>
                                        <span class="fs_stat_value">{{ formatStatValue(stats.unassignedTickets) }}</span>
                                    </div>
                                </div>
                                <div class="fs_workload_divider"></div>
                                <div class="fs_workload_card">
                                    <span class="fs_workload_card_icon fs_workload_card_icon--info">
                                        <IconPack icon-key="history_line" :width="20" :height="20" />
                                    </span>
                                    <div class="fs_workload_card_text">
                                        <p class="fs_stat_label">{{ $t("Avg. Waiting Time") }}<InfoTip :content="$t('Average time the tickets awaiting reply have been waiting. The date range does not change this number.')" /></p>
                                        <span class="fs_stat_value">{{ stats.avgWaitingTime }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Overall Ticket Stats -->
                    <div class="fs_overview_section">
                        <div class="fs_section_header">
                            <h4 class="fs_section_title">{{ $t("Overall Ticket Stats") }}</h4>
                        </div>
                        <div class="fs_section_body">
                            <div class="fs_stat_cards_row">
                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("New Tickets") }}</p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.newTickets) }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="fs_stat_divider"></div>

                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Not Responded Yet") }}<InfoTip :content="$t('Tickets created in the date range that have no reply yet.')" /></p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.notResponded) }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="fs_stat_divider"></div>

                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Closed Ticket") }}</p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.closedTicket) }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="fs_chart_divider"></div>

                            <div class="fs_chart_section">
                                <div class="fs_chart_header">
                                    <h5 class="fs_chart_title">{{ ticketChartTitle }}</h5>
                                    <div class="fs_chart_legend">
                                        <span class="fs_legend_dot" :style="{ background: 'var(--fs-chart-primary, #0CBE7E)' }"></span>
                                        <span class="fs_legend_text">{{ $t("Number of tickets") }}</span>
                                    </div>
                                </div>
                                <div class="fs_chart_container" style="height: 220px;">
                                    <bar-chart-base
                                        v-if="hourlyTicketChartData"
                                        :chartData="hourlyTicketChartData"
                                        :bar-max-width="12"
                                        :bar-radius="2"
                                    ></bar-chart-base>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Agent Response Stats -->
                    <div class="fs_overview_section">
                        <div class="fs_section_header">
                            <h4 class="fs_section_title">{{ $t("Agent Response Stats") }}</h4>
                        </div>
                        <div class="fs_section_body">
                            <div class="fs_stat_cards_row">
                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Total Responses") }}</p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.totalResponses) }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="fs_stat_divider"></div>

                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Tickets Handled") }}<InfoTip :content="$t('Tickets that got at least one agent reply in the date range.')" /></p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.ticketsHandled) }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="fs_stat_divider"></div>

                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Active Agents") }}</p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.activeAgents) }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="fs_stat_divider"></div>

                                <div class="fs_stat_card">
                                    <div class="fs_stat_content">
                                        <p class="fs_stat_label">{{ $t("Avg. Response") }}<InfoTip :content="$t('Agent replies per active agent in the date range.')" /></p>
                                        <div class="fs_stat_value_row">
                                            <span class="fs_stat_value">{{ formatStatValue(stats.avgResponse) }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="fs_chart_divider"></div>

                            <div class="fs_chart_section">
                                <div class="fs_chart_header">
                                    <h5 class="fs_chart_title">{{ responseChartTitle }}</h5>
                                    <div class="fs_chart_legend">
                                        <span class="fs_legend_dot" :style="{ background: 'var(--fs-chart-primary, #0CBE7E)' }"></span>
                                        <span class="fs_legend_text">{{ $t("Number of responses") }}</span>
                                    </div>
                                </div>
                                <div class="fs_chart_container" style="height: 220px;">
                                    <bar-chart-base
                                        v-if="hourlyAgentResponseChartData"
                                        :chartData="hourlyAgentResponseChartData"
                                        :bar-max-width="12"
                                        :bar-radius="2"
                                    ></bar-chart-base>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Side Column -->
                <div class="fs_ticket_overview_col_side">
                    <!-- Product Distribution by Tickets -->
                    <div class="fs_overview_section">
                        <div class="fs_section_header">
                            <h4 class="fs_section_title">{{ $t("Product Distribution by Tickets") }}</h4>
                        </div>
                        <div class="fs_section_body fs_product_dist_body">
                            <div class="fs_product_total">
                                <span class="fs_total_label">{{ $t("Total Tickets") }}</span>
                                <span class="fs_total_value">{{ formatStatValue(ticketDistribution.total) }}</span>
                            </div>
                            <div class="fs_product_bar_list">
                                <div
                                    class="fs_product_bar_item"
                                    v-for="(product, index) in ticketDistribution.products"
                                    :key="index"
                                >
                                    <div class="fs_product_bar_row">
                                        <span class="fs_product_name">{{ product.name }}</span>
                                        <span class="fs_product_count">{{ formatStatValue(product.tickets) }}</span>
                                    </div>
                                    <div class="fs_horizontal_bar_track">
                                        <div
                                            class="fs_horizontal_bar_fill"
                                            :style="{ width: product.percent + '%', background: getProductColor(index) }"
                                        ></div>
                                    </div>
                                </div>
                            </div>
                            <el-button
                                type="default"
                                size="small"
                                class="fs_outline_btn fs_view_details_btn"
                                @click="handleViewDetails"
                            >
                                {{ $t("View Details") }}
                            </el-button>
                        </div>
                    </div>

                    <!-- Same-Day Response Rate -->
                    <div class="fs_overview_section" style="margin-top: 24px;">
                        <div class="fs_section_header">
                            <h4 class="fs_section_title">{{ $t("Same-Day Response Rate") }}<InfoTip :content="$t('Tickets created in the date range whose first agent reply came on the same day.')" /></h4>
                        </div>
                        <div class="fs_section_body">
                            <div class="fs_chart_container" style="height: 220px;">
                                <donut-chart
                                    v-if="responseChartItems"
                                    :items="responseChartItems"
                                    :total="sameDayResponse.total"
                                    :total-label="$t('Total Responses')"
                                    :format-value="formatStatValue"
                                ></donut-chart>
                            </div>
                            <div class="fs_product_list">
                                <div
                                    class="fs_product_item"
                                    v-for="(category, index) in sameDayResponse.categories"
                                    :key="index"
                                >
                                    <div class="fs_product_info">
                                        <span class="fs_product_swatch">
                                            <span class="fs_product_dot" :style="{ background: getResponseColor(index) }"></span>
                                        </span>
                                        <span class="fs_product_name">{{ category.name }}</span>
                                    </div>
                                    <span class="fs_product_count">{{ formatStatValue(category.responses) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Shown instead of the report when Pro is not active -->
        <div v-else class="fs_report_pro_showcase">
            <ProShowcase
                :feature="$t('Ticket Overview')"
                :heading="$t('See how your support queue is moving')"
                :description="$t('Follow new, closed and waiting tickets day by day, with response and waiting times, so you always know how the queue is moving.')"
                :specifics="promoSpecifics"
                utm-content="feature_lock_report_ticket-overview"
                docs-url="https://docs.fluentsupport.com/ticket-overview"
            >
                <template #preview>
                    <div class="fs_pro_preview">
                        <div class="fs_pro_preview_card fs_pro_preview_fields">
                            <div class="fs_pro_preview_title">
                                <span class="fs_pro_preview_checkbox"></span>
                                {{ $t('Last 30 days') }}
                            </div>
                            <div class="fs_pro_preview_row fs_pro_preview_reveal" style="--fs-row-index: 0">
                                <span class="fs_pro_preview_row_label">{{ $t('New Tickets') }}</span>
                                <span class="fs_pro_preview_row_value">1,284</span>
                            </div>
                            <div class="fs_pro_preview_row fs_pro_preview_reveal" style="--fs-row-index: 1">
                                <span class="fs_pro_preview_row_label">{{ $t('Closed Ticket') }}</span>
                                <span class="fs_pro_preview_row_value">1,190</span>
                            </div>
                            <div class="fs_pro_preview_row fs_pro_preview_row_focal fs_pro_preview_reveal" style="--fs-row-index: 2">
                                <span class="fs_pro_preview_row_label">{{ $t('Avg. Response') }}</span>
                                <span class="fs_pro_preview_badge fs_pro_preview_badge_success">1h 12m</span>
                            </div>
                        </div>
                    </div>
                </template>
            </ProShowcase>
        </div>
    </div>
</template>

<script type="text/babel">
import BarChartBase from "../Charts/BarChartBase";
import IconPack from "@/admin/Components/IconPack.vue";
import InfoTip from "@/admin/Components/InfoTip.vue";
import LiveSnapshotSelector from "./Parts/LiveSnapshotSelector.vue";
import SnapshotBanner from "./Parts/SnapshotBanner.vue";
import ProShowcase from "@/admin/Components/ProShowcase.vue";
import DonutChart from "../Charts/DonutChart.vue";
import { ArrowDown } from "@element-plus/icons-vue";
import { shortcuts } from "../Utils/dateShortCuts";
import { formatDateRangeForDisplay, formatStatValue, isFutureDate, isSameDateRange } from "../Utils/reportHelpers";
import dayjs from "dayjs";

export default {
    name: "TicketOverview",
    props: ["url", "date_range"],
    emits: ["date-change", "navigate-tab"],
    components: {
        InfoTip,
        BarChartBase,
        IconPack,
        LiveSnapshotSelector,
        SnapshotBanner,
        DonutChart,
        ArrowDown,
        ProShowcase
    },
    data() {
        return {
            loading: false,
            fetchError: false,
            fetchRequestId: 0,
            liveMode: "live",
            selectedSnapshot: null,
            preSnapshotDateRange: null,
            selectedProductId: "all",
            products: [],
            localDateRange: this.date_range,
            shortcuts: shortcuts,
            activityGranularity: "hour",
            stats: {
                needsAttention: false,
                awaitingReply: 0,
                unassignedTickets: 0,
                avgWaitingTime: "--",
                newTickets: 0,
                notResponded: 0,
                closedTicket: 0,
                totalResponses: 0,
                ticketsHandled: 0,
                activeAgents: 0,
                avgResponse: 0,
            },
            ticketDistribution: {
                total: 0,
                products: []
            },
            sameDayResponse: {
                total: 0,
                categories: []
            },
            hourlyTicketChartData: null,
            hourlyAgentResponseChartData: null,
            responseChartItems: null
        };
    },
    computed: {
        promoSpecifics() {
            return [
                this.$t('New, closed and waiting tickets for any date range'),
                this.$t('Average response and waiting times'),
                this.$t('Daily and hourly ticket and response charts')
            ];
        },
        productOptions() {
            return [
                { id: "all", name: this.$t("All Products") },
                ...this.products.map(product => ({ id: product.id, name: product.name }))
            ];
        },
        selectedProductLabel() {
            const product = this.productOptions.find(item => item.id === this.selectedProductId);
            return product ? product.name : this.$t("All Products");
        },
        formattedDateRange() {
            return formatDateRangeForDisplay(this.localDateRange);
        },
        ticketChartTitle() {
            return this.activityGranularity === "day" ? this.$t("Daily Ticket Creation") : this.$t("Hourly Ticket Creation");
        },
        responseChartTitle() {
            return this.activityGranularity === "day" ? this.$t("Daily Response Distribution") : this.$t("Hourly Response Distribution");
        },
        isSnapshotMode() {
            return this.liveMode === "snapshot" && !!this.selectedSnapshot;
        }
    },
    watch: {
        date_range: {
            handler(newVal) {
                if (this.isSameDateRange(newVal, this.localDateRange)) {
                    return;
                }
                if (this.isSnapshotMode) {
                    this.preSnapshotDateRange = newVal;
                    return;
                }
                this.localDateRange = newVal;
                this.fetchTicketOverview();
            },
            deep: true
        }
    },
    methods: {
        formatStatValue,
        handleLiveSnapshotChange({ mode, snapshot }) {
            this.liveMode = mode;
            this.selectedSnapshot = snapshot;
            if (mode === "snapshot" && snapshot) {
                if (!this.preSnapshotDateRange) {
                    this.preSnapshotDateRange = this.localDateRange;
                }
                this.fetchSnapshotData(snapshot.id);
            } else {
                if (this.preSnapshotDateRange) {
                    this.localDateRange = this.preSnapshotDateRange;
                    this.preSnapshotDateRange = null;
                }
                this.fetchTicketOverview();
            }
        },
        fetchSnapshotData(id) {
            this.loading = true;
            this.fetchError = false;
            const requestId = ++this.fetchRequestId;
            this.$get("advanced-reports/snapshots/" + id)
                .then((response) => {
                    if (requestId !== this.fetchRequestId) {
                        return;
                    }
                    this.applyTicketOverviewResponse(response.data);
                })
                .catch((error) => {
                    if (requestId !== this.fetchRequestId) {
                        return;
                    }
                    this.resetStats();
                    this.fetchError = true;
                    this.$handleError(error);
                })
                .always(() => {
                    if (requestId !== this.fetchRequestId) {
                        return;
                    }
                    this.loading = false;
                });
        },
        retryFetch() {
            if (this.isSnapshotMode) {
                this.fetchSnapshotData(this.selectedSnapshot.id);
            } else {
                this.fetchTicketOverview();
            }
        },
        handleProductChange(productId) {
            this.selectedProductId = productId;
            this.fetchTicketOverview();
        },
        disabledDate: isFutureDate,
        isSameDateRange,
        handleDateChange() {
            this.$emit('date-change', this.localDateRange);
            this.fetchTicketOverview();
        },
        handleViewDetails() {
            this.$emit('navigate-tab', 'product-insight');
        },
        getProductColor(index) {
            const computedStyle = getComputedStyle(document.documentElement);
            const colors = [
                computedStyle.getPropertyValue('--fs-chart-secondary').trim() || '#47C2FF',
                computedStyle.getPropertyValue('--fs-chart-quaternary').trim() || '#7D52F4',
                computedStyle.getPropertyValue('--fs-chart-warning').trim() || '#FA7319',
                computedStyle.getPropertyValue('--fs-chart-info').trim() || '#335CFF',
                computedStyle.getPropertyValue('--fs-chart-success').trim() || '#1FC16B',
            ];
            return colors[index % colors.length];
        },
        getResponseColor(index) {
            const computedStyle = getComputedStyle(document.documentElement);
            const colors = [
                computedStyle.getPropertyValue('--fs-chart-quinary').trim() || '#FF8447',
                computedStyle.getPropertyValue('--fs-chart-primary').trim() || '#0CBE7E',
            ];
            return colors[index % colors.length];
        },
        setupHourlyTicketChart(labels, data) {
            const computedStyle = getComputedStyle(document.documentElement);
            const chartColor = computedStyle.getPropertyValue('--fs-chart-primary').trim() || '#0CBE7E';
            this.hourlyTicketChartData = {
                labels,
                datasets: [{
                    label: this.$t("Number of tickets"),
                    backgroundColor: chartColor,
                    data,
                }]
            };
        },
        setupHourlyAgentResponseChart(labels, data) {
            const computedStyle = getComputedStyle(document.documentElement);
            const chartColor = computedStyle.getPropertyValue('--fs-chart-primary').trim() || '#0CBE7E';
            this.hourlyAgentResponseChartData = {
                labels,
                datasets: [{
                    label: this.$t("Number of responses"),
                    backgroundColor: chartColor,
                    data,
                }]
            };
        },
        setupResponseChart() {
            this.responseChartItems = this.sameDayResponse.categories.map((category, index) => ({
                name: category.name,
                value: category.responses,
                color: this.getResponseColor(index)
            }));
        },
        resetStats() {
            this.stats = {
                needsAttention: false,
                awaitingReply: 0,
                unassignedTickets: 0,
                avgWaitingTime: "--",
                newTickets: 0,
                notResponded: 0,
                closedTicket: 0,
                totalResponses: 0,
                ticketsHandled: 0,
                activeAgents: 0,
                avgResponse: 0,
            };
            this.ticketDistribution = { total: 0, products: [] };
            this.sameDayResponse = { total: 0, categories: [] };
            this.hourlyTicketChartData = null;
            this.hourlyAgentResponseChartData = null;
            this.responseChartItems = null;
        },
        applyTicketOverviewResponse(response) {
            if (response.snapshot_range) {
                this.localDateRange = [response.snapshot_range.from, response.snapshot_range.to];
            }
            const workload = response.workload;
            const tickets = response.tickets;
            const agentResponses = response.agent_responses;
            const sameDay = response.same_day_response;

            this.stats = {
                needsAttention: workload.awaiting_reply > 0,
                awaitingReply: workload.awaiting_reply,
                unassignedTickets: workload.unassigned,
                avgWaitingTime: workload.avg_wait || "--",
                newTickets: tickets.new,
                notResponded: tickets.not_responded,
                closedTicket: tickets.closed,
                totalResponses: agentResponses.total_responses,
                ticketsHandled: agentResponses.tickets_handled,
                activeAgents: agentResponses.active_agents,
                avgResponse: agentResponses.avg_per_agent,
            };

            this.ticketDistribution = {
                total: response.product_distribution.total,
                products: response.product_distribution.products.map((product) => ({
                    name: product.name,
                    tickets: product.tickets,
                    percent: product.percent
                }))
            };

            this.products = response.products;

            this.sameDayResponse = {
                total: sameDay.same_day + sameDay.not_same_day,
                categories: [
                    { name: this.$t("Answered same day"), responses: sameDay.same_day },
                    { name: this.$t("Not answered same day"), responses: sameDay.not_same_day },
                ]
            };

            this.activityGranularity = response.activity.granularity;
            const labels = response.activity.granularity === "day"
                ? response.activity.labels.map((date) => dayjs(date).format(this.$siteFormat("short", "MMM D")))
                : response.activity.labels;

            this.setupHourlyTicketChart(labels, response.activity.ticket_creation);
            this.setupHourlyAgentResponseChart(labels, response.activity.agent_replies);
            this.setupResponseChart();
        },
        fetchTicketOverview() {
            if (!this.has_pro) {
                return;
            }
            if (!this.localDateRange || this.localDateRange.length !== 2) {
                // Invalidate any in-flight request so its callbacks can't
                // repopulate the page after the range has been cleared.
                this.fetchRequestId++;
                this.loading = false;
                this.fetchError = false;
                this.resetStats();
                this.selectedProductId = "all";
                this.products = [];
                return;
            }
            this.loading = true;
            this.fetchError = false;
            const requestId = ++this.fetchRequestId;
            const [from, to] = this.localDateRange;
            const params = { from, to };
            if (this.selectedProductId !== "all") {
                params.product_id = this.selectedProductId;
            }
            this.$get("advanced-reports/ticket-overview", params)
                .then((response) => {
                    if (requestId !== this.fetchRequestId) {
                        return; // a newer request has already superseded this one
                    }
                    this.applyTicketOverviewResponse(response);
                })
                .catch((error) => {
                    if (requestId !== this.fetchRequestId) {
                        return;
                    }
                    this.resetStats();
                    this.fetchError = true;
                    this.$handleError(error);
                })
                .always(() => {
                    if (requestId !== this.fetchRequestId) {
                        return;
                    }
                    this.loading = false;
                });
        }
    },
    mounted() {
        this.fetchTicketOverview();
    }
};
</script>
