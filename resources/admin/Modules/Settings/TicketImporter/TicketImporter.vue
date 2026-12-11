<template>
    <div class="fs_ticket_importer">
        <div class="fs_box_wrapper">
            <div class="fs_box_header">
                <div class="fs_box_head">
                    <h3>{{ $t('Ticket Migration Settings') }}</h3>
                </div>
            </div>
            <div v-if="!first_loading" class="fs_box_body fs_importer_body" v-loading="loading">
                <div v-if="settings.length" class="fs_importer_list">
                    <div v-for="group in groups" :key="group.key" class="fs_importer_group">
                        <div class="fs_importer_group_label">{{ group.label }}</div>
                        <div v-for="setting in group.items" :key="setting.handler" class="fs_importer_item">
                            <div class="fs_importer_item_content">
                                <div class="fs_importer_content">
                                    <h3 class="fs_importer_title">
                                        {{ setting.name }}
                                        <span v-if="setting.last_migrated" class="fs_last_migration_inline">
                                            <!-- translators: %s is the date of the last migration -->
                                            {{ $t('(Last migration: %s)', setting.last_migrated) }}
                                        </span>
                                    </h3>
                                    <p class="fs_importer_description">
                                        <template v-if="setting?.type=='sass'">
                                            <!-- translators: %s is the name of the help desk to import from, e.g. Zendesk -->
                                            {{ $t('Migrate tickets from %s in one click.', setting.name) }}
                                        </template>
                                        <template v-else>
                                            <!-- translators: %1$s is the number of tickets, %2$s the number of replies, %3$s the number of customers to migrate -->
                                            {{ $t('Ready to import. Tickets: %1$s, replies: %2$s, customers: %3$s. Tickets that were already migrated are skipped.', setting.tickets, setting.replies, setting.customers) }}
                                        </template>
                                    </p>


                                </div>

                                <div class="fs_importer_actions">
                                    <template v-if="imporing && currently_importing == setting.handler">
                                        <el-button disabled plain>
                                            {{ $t('Importing...') }}
                                        </el-button>
                                    </template>
                                    <template v-else-if="deleting && currently_importing == setting.handler">
                                        <el-button disabled plain>
                                            {{ $t('Deleting...') }}
                                        </el-button>
                                    </template>
                                    <template v-else>
                                        <el-button
                                            v-if="setting.type=='sass'"
                                            class="fs_outline_btn"
                                            @click="(openSettings=true)&&(currently_importing=setting.handler)"
                                            plain>
                                            {{ $t('Import Tickets') }}
                                        </el-button>
                                        <el-button
                                            v-else
                                            class="fs_outline_btn"
                                            @click="importTickets(setting.handler)"
                                            plain>
                                            {{ $t('Import Tickets') }}
                                        </el-button>
                                    </template>
                                </div>
                            </div>

                                <!-- Progress bars -->
                            <div class="fs_progress_wrap">
                                <div v-if="imporing && currently_importing == setting.handler" class="fs_progress_container">
                                    <div class="fs_progress_line">
                                        <div class="fs_progress_text_wrapper">
                                            <span v-if="rate_limit_wait" class="fs_progress_text">
                                                <!-- translators: %s: number of seconds -->
                                                {{ $t('Rate limited by the source. Continuing in %s seconds...', rate_limit_wait) }}
                                            </span>
                                            <span v-else class="fs_progress_text">{{ $t('Migrating...') }}</span>
                                            <span class="fs_progress_percentage">{{ completed }}%</span>
                                        </div>

                                        <div class="fs_progress_bar_wrapper">
                                            <el-progress
                                                :text-inside="false"
                                                :stroke-width="8"
                                                :percentage="completed"
                                                :show-text="false"
                                            />
                                        </div>
                                    </div>
                                </div>

                                <div v-if="deleting && currently_importing == setting.handler"  class="fs_progress_container">
                                    <div class="fs_progress_line">
                                        <span class="fs_progress_text">{{ $t('Deleting...') }}</span>
                                        <div class="fs_progress_bar_wrapper">
                                            <el-progress
                                                :stroke-width="8"
                                                :percentage="50"
                                                status="exception"
                                                :indeterminate="true"
                                                :show-text="false"
                                            />
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-else class="fs_no_importers">
                    <h2>{{ $t('Import from other Support Tickets Plugins') }}</h2>
                    <p>{{ $t('Ticket_Migration_Plugins_Help') }}</p>
                    <p>{{ $t('Currently no migration is available for this site') }}</p>
                </div>
            </div>

            <div class="fs_box_body" v-else>
                <el-skeleton animated>
                    <template #template>
                        <div v-for="n in 3" :key="n">
                            <div style="display: flex; justify-content: space-between; align-items: center; gap: 16px;">
                                <div style="flex: 1;">
                                    <el-skeleton-item variant="text" style="width: 30%; height: 18px;" />
                                    <el-skeleton-item variant="text" style="width: 70%; margin-top: 8px;" />
                                </div>
                                <el-skeleton-item variant="button" style="width: 120px;" />
                            </div>
                            <hr v-if="n < 3" class="fs_divider">
                        </div>
                    </template>
                </el-skeleton>
            </div>

            <!-- Delete confirmation dialog -->
            <el-dialog
                v-if="!had_tickets"
                v-model="import_done"
                :title="$t('Delete Imported Tickets')"
                width="440px"
                class="fs_dialog"
                :append-to-body="true"
            >
                <span>{{ $t('Do you want to delete all imported tickets and their data?') }}</span>
                <template #footer>
                    <span class="fs_dialog_footer">
                        <el-button class="fs_outline_btn" @click="import_done = false">{{ $t('Cancel') }}</el-button>
                        <el-button class="fs_filled_btn" @click="deleteOldTicketsWithData(currently_importing)">
                            {{ $t('Delete') }}
                        </el-button>
                    </span>
                </template>
            </el-dialog>

            <!-- Importer configuration modals -->
            <el-dialog
                v-if="currently_importing=='helpscout'"
                v-model="openSettings"
                :title="$t('Configure Help Scout Import')"
                width="60%"
                class="fs_dialog fs_dialog_md"
            >
                <help-scout-importer
                    :show="openSettings"
                    :settings="config"
                    :previously_imported="previous_migration_data.helpscout?.previously_imported"
                    @restart_previous_migration="restartTicketMigration('helpscout')"
                    @import="importTickets(currently_importing)"
                    @close="openSettings=false"
                />
            </el-dialog>

            <el-dialog
                v-if="currently_importing=='freshdesk'"
                v-model="openSettings"
                :title="$t('Configure FreshDesk Import')"
                width="60%"
                class="fs_dialog fs_dialog_md"
            >
                <fresh-desk-importer
                    :show="openSettings"
                    :settings="config"
                    :previously_imported="previous_migration_data.freshdesk?.previously_imported"
                    @restart_previous_migration="restartTicketMigration('freshdesk')"
                    @import="importTickets(currently_importing)"
                    @close="openSettings=false"
                />
            </el-dialog>

            <el-dialog
                v-if="currently_importing=='zendesk'"
                v-model="openSettings"
                :title="$t('Configure Zendesk Import')"
                width="60%"
                class="fs_dialog fs_dialog_md"
            >
                <zendesk-importer
                    :show="openSettings"
                    :settings="config"
                    :previously_imported="previous_migration_data.zendesk?.previously_imported"
                    @restart_previous_migration="restartTicketMigration('zendesk')"
                    @import="importTickets(currently_importing)"
                    @close="openSettings=false"
                />
            </el-dialog>
        </div>
    </div>
</template>

<script type="text/babel">
import HelpScoutImporter from './HelpScout/HelpScoutImporter.vue';
import FreshDeskImporter from './FreshDesk/FreshDeskImporter.vue';
import ZendeskImporter from './Zendesk/ZendeskImporter';
export default {
    name: 'TicketImporter',
    components: {
        HelpScoutImporter,
        FreshDeskImporter,
        ZendeskImporter
    },
    data() {
        return {
            settings: [],
            imporing: false,
            rate_limit_wait: 0,
            importRetryTimer: null,
            import_page: 1,
            total_tickets: 0,
            completedPercentage: 0,
            completed: 0,
            loading: false,
            first_loading: true,
            currently_importing: '',
            import_done: false,
            deleting: false,
            delete_page: 1,
            openSettings: false,
            config:{},
            sass_systems: ['helpscout', 'freshdesk','zendesk'],
            import_from_sass: false,
            had_tickets: true,
            can_delete_source: false,
            previous_migration_data: []
        }
    },

    computed: {
        groups() {
            return [
                { key: 'sass', label: this.$t('Help desk services'), items: this.settings.filter(setting => setting.type == 'sass') },
                { key: 'plugin', label: this.$t('WordPress plugins'), items: this.settings.filter(setting => setting.type != 'sass') }
            ].filter(group => group.items.length);
        }
    },

    methods: {
        getImporterIcon(handler) {
            // Use the existing importer icon for all importers
            return this.appVars.asset_url + '/images/importer.svg';
        },
        fetchSettings() {
            this.loading = true;
            this.$get('ticket_importer').then((response) => {
                this.settings = response.stats;
                this.can_delete_source = !!response.can_delete_source;
                this.settings.forEach((setting) => {
                    const handler = setting.handler;
                    this.previous_migration_data[handler] = setting;
                });
            })
                .catch((e) => {
                    this.$handleError(e);
                })
                .always(() => {
                    this.loading = false;
                    this.first_loading = false;
                });
        },
        restartTicketMigration(handler) {
            const previousData = this.previous_migration_data[handler].previously_imported;
            this.import_page = previousData.next_page;
            if (previousData.cursor) {
                this.config.cursor = previousData.cursor;
            }
            if (previousData.next_page_url) {
                this.config.next_page_url = previousData.next_page_url;
            }
            if (previousData.include_archived) {
                this.config.include_archived = previousData.include_archived;
            }
            this.importTickets(handler);
        },
        importTickets(handler) {
            this.imporing = true;

            if (this.openSettings) {
                this.openSettings = false;
            }

            this.currently_importing = handler;
            let query = {
                handler: handler,
                page: this.import_page
            };

            if (this.config){
                query.query = {
                    access_token: this.config.access_token,
                    mailbox: this.config.mailbox_id,
                };
            }

            if(this.config.domain){
                query.query.domain = this.config.domain;
            }

            if(this.config.email){
                query.query.email = this.config.email;
            }

            if(this.config.cursor){
                query.query.cursor = this.config.cursor;
            }

            if(this.config.next_page_url){
                query.query.next_page_url = this.config.next_page_url;
            }

            if(this.config.include_archived){
                query.query.include_archived = true;
            }

            this.$post('ticket_importer/import', query)
                .then(response => {
                    if(response.error){
                        this.$notify({
                            type: 'error',
                            message: response.message,
                            position: 'bottom-right'
                        })
                        this.imporing = false;
                        return;
                    }

                    if (response.rate_limited) {
                        // The source asked us to slow down. Wait in the browser (a server
                        // wait would hit the host's time limit), then run the same page again.
                        this.import_page = response.next_page;
                        if (response.total_tickets) {
                            this.total_tickets = response.total_tickets;
                            this.completed = response.completed;
                        }
                        this.rate_limit_wait = response.retry_after;
                        this.importRetryTimer = setTimeout(() => {
                            this.rate_limit_wait = 0;
                            this.importTickets(handler);
                        }, response.retry_after * 1000);
                        return;
                    }

                    if (response.has_more) {
                        this.import_page = response.next_page;
                        this.total_tickets = response.total_tickets;
                        this.completed = response.completed;
                        if (response.cursor) {
                            this.config.cursor = response.cursor;
                        }
                        if (response.next_page_url) {
                            this.config.next_page_url = response.next_page_url;
                        }
                        this.$nextTick(() => {
                            this.importTickets(handler);
                        });
                    } else {
                        this.$notify({
                            type: 'success',
                            message: response.message,
                            position: 'bottom-right'
                        })
                        this.imporing = false;

                        if(response.had_tickets){
                            this.had_tickets = response.had_tickets == 'yes' ? false : true;
                        }

                        if(!this.sass_systems.includes(handler)){
                            // Deleting the source plugin's data needs a site administrator.
                            this.import_done = this.can_delete_source;
                        } else{
                            this.config = {};
                            this.import_from_sass = true;
                        }
                        this.import_page = 1;

                        this.fetchSettings();
                    }
                })
                .catch((error) => {
                    this.imporing = false;
                    this.$handleError(error);
                })
        },
        deleteOldTicketsWithData(handler) {
            this.deleting = true;
            this.import_done = false;
            this.currently_importing = handler;

            this.$del('ticket_importer/delete', {
                page: this.delete_page,
                handler: handler
            })
                .then(response => {
                    if (response.has_more) {
                        this.delete_page = response.next_page;
                        this.$nextTick(() => {
                            this.deleteOldTicketsWithData(handler);
                        });
                    } else {
                        this.$notify({
                            type: 'success',
                            message: response.message,
                            position: 'bottom-right'
                        })
                        this.deleting = false;
                        this.fetchSettings();
                    }
                })
                .catch(e => {
                    this.deleting = false;
                    this.$handleError(e);
                })
        }
    },

    mounted() {
        this.fetchSettings();
        this.$setTitle('Ticket Migrator');
    },

    beforeUnmount() {
        clearTimeout(this.importRetryTimer);
    }
}
</script>

<style lang="scss" scoped>

</style>
