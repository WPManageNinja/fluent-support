<template>
    <div class="fs_tickets_by_product">
        <div v-if="hasData" class="fs_product_grid">
            <router-link
                v-for="(stat, productId) in component_data"
                :key="productId"
                :to="productLink(productId)"
                class="fs_product_item fs_product_item_link"
            >
                <p class="fs_product_label">{{ stat.title }}</p>
                <p class="fs_product_count">{{ stat.count }}</p>
            </router-link>
        </div>
        
        <div v-else class="fs_no_products">
            <span>
                {{ $t('No product data available') }}
            </span>
        </div>
    </div>
</template>

<script>
export default {
    name: "TicketsByProduct",
    props: {
        component_data: {
            type: Object,
            default: () => ({})
        }
    },
    methods: {
        // The same tickets the count covers: open and waiting for a reply
        productLink(productId) {
            return {
                name: 'tickets',
                query: { filter_type: 'simple', status_type: 'open', waiting_for_reply: 'yes', product_id: productId }
            };
        }
    },
    computed: {
        hasData() {
            return this.component_data && 
                   typeof this.component_data === 'object' && 
                   Object.keys(this.component_data).length > 0;
        }
    }
};
</script>
