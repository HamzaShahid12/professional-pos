<script setup>
import ProductPicker from './ProductPicker.vue';
import { computed } from 'vue';
import AppIcon from '../Common/AppIcon.vue';
import { fromUnits, priceLine, toUnits } from '../../Utils/pricing';

/**
 * Editable list of stock lines. Each line: { product, variant_id, quantity, unit_cost, batch_number, expiry_date }.
 * `withCost` shows the unit cost field (stock increases); `withBatch` shows batch/expiry for expiry-tracked products.
 */
const lines = defineModel({ type: Array, required: true });
const props = defineProps({ errors: { type: Object, default: () => ({}) }, withCost: Boolean, withBatch: Boolean, withDiscount: Boolean, withTax: Boolean, totalLabel: { type: String, default: 'Total value' }, currencyCode: { type: String, default: '' }, decimals: { type: Number, default: 2 } });

function add(product) {
    const existing = !product.has_variants && lines.value.find((l) => l.product.id === product.id);
    if (existing) return; // one line per product; edit its quantity instead
    lines.value.push({
        product,
        variant_id: product.has_variants ? '' : null,
        quantity: '1',
        unit_cost: props.withCost ? (product.purchase_price ?? '') : '',
        discount: '',
        batch_number: '',
        expiry_date: '',
    });
}

const remove = (i) => lines.value.splice(i, 1);

// Live purchase totals (same rules as the server: discount first, inclusive tax inside the cost, exclusive tax on top).
// The server recalculates when you save and its figures are the ones stored.
const priced = computed(() => lines.value.map((l) => {
    const known = !props.withTax || Array.isArray(l.product.taxes);
    const r = priceLine({ quantity: l.quantity, unit_price: l.unit_cost, discount: l.discount, taxes: props.withTax && known ? l.product.taxes : [] });
    return r ? { ...r, approx: !known } : null;
}));
const money = (units) => {
    const n = Number(fromUnits(units));
    return n.toLocaleString(undefined, { minimumFractionDigits: props.decimals, maximumFractionDigits: props.decimals });
};
const lineTotal = (i) => (priced.value[i] ? money(toUnits(priced.value[i].line_total)) : '—');
const summary = computed(() => {
    const t = { qty: 0n, subtotal: 0n, discount: 0n, tax: 0n, total: 0n, approx: false, count: 0 };
    priced.value.forEach((r, i) => {
        if (!r) return;
        t.count++;
        t.qty += toUnits(lines.value[i].quantity) ?? 0n;
        t.subtotal += toUnits(r.net_amount); t.discount += toUnits(r.discount); t.tax += toUnits(r.tax_amount); t.total += toUnits(r.line_total);
        t.approx ||= r.approx;
    });
    return t;
});
const err = (i, f) => props.errors[`items.${i}.${f}`];
</script>

<template>
    <div>
        <ProductPicker @select="add" />
        <p v-if="errors.items" class="error-text" style="margin: 8px 0 0">{{ errors.items }}</p>
        <div v-if="lines.length" class="table-wrap" style="margin-top: 12px">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th><th style="width: 130px">Quantity</th>
                        <th v-if="withCost" style="width: 140px">Unit cost</th>
                        <th v-if="withDiscount" style="width: 120px">Discount</th>
                        <th v-if="withCost" class="text-right" style="width: 150px">Line total</th>
                        <th v-if="withBatch" style="width: 150px">Batch no.</th>
                        <th v-if="withBatch" style="width: 160px">Expiry</th>
                        <th style="width: 40px" />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(l, i) in lines" :key="`${l.product.id}-${i}`">
                        <td>
                            <strong>{{ l.product.name }}</strong>
                            <div class="muted mono">{{ l.product.sku }}</div>
                            <select v-if="l.product.has_variants" v-model="l.variant_id" class="select" style="margin-top: 6px" :aria-label="`Variant of ${l.product.name}`">
                                <option value="">Choose variant…</option>
                                <option v-for="v in l.product.variants" :key="v.id" :value="v.id">{{ v.name }}</option>
                            </select>
                            <span v-if="err(i, 'variant_id') || err(i, 'product_id')" class="error-text">{{ err(i, 'variant_id') || err(i, 'product_id') }}</span>
                        </td>
                        <td>
                            <input v-model="l.quantity" class="input" type="number" min="0" :step="l.product.allow_decimal ? 'any' : '1'" :aria-label="`Quantity of ${l.product.name}`">
                            <span class="muted">{{ l.product.unit }}</span>
                            <span v-if="err(i, 'quantity')" class="error-text" style="display: block">{{ err(i, 'quantity') }}</span>
                        </td>
                        <td v-if="withCost">
                            <input v-model="l.unit_cost" class="input" type="number" min="0" step="0.0001" :aria-label="`Unit cost of ${l.product.name}`">
                            <span v-if="err(i, 'unit_cost')" class="error-text">{{ err(i, 'unit_cost') }}</span>
                        </td>
                        <td v-if="withDiscount">
                            <input v-model="l.discount" class="input" type="number" min="0" step="0.01" :aria-label="`Discount on ${l.product.name}`">
                            <span v-if="err(i, 'discount')" class="error-text">{{ err(i, 'discount') }}</span>
                        </td>
                        <td v-if="withCost" class="text-right"><strong class="line-total">{{ lineTotal(i) }}</strong></td>
                        <td v-if="withBatch">
                            <input v-if="l.product.track_expiry" v-model="l.batch_number" class="input" :aria-label="`Batch of ${l.product.name}`">
                            <span v-else class="muted">—</span>
                            <span v-if="err(i, 'batch_number')" class="error-text">{{ err(i, 'batch_number') }}</span>
                        </td>
                        <td v-if="withBatch">
                            <input v-if="l.product.track_expiry" v-model="l.expiry_date" class="input" type="date" :aria-label="`Expiry of ${l.product.name}`">
                            <span v-else class="muted">—</span>
                            <span v-if="err(i, 'expiry_date')" class="error-text">{{ err(i, 'expiry_date') }}</span>
                        </td>
                        <td><button type="button" class="btn btn-ghost btn-sm" :aria-label="`Remove ${l.product.name}`" @click="remove(i)"><AppIcon name="x" :size="16" /></button></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="withCost && lines.length" class="totals-box">
            <div class="totals-grid">
                <div><span>Products</span><strong>{{ lines.length }}</strong></div>
                <div><span>Total quantity</span><strong>{{ Number(fromUnits(summary.qty)).toLocaleString(undefined, { maximumFractionDigits: 4 }) }}</strong></div>
                <div><span>Subtotal</span><strong>{{ money(summary.subtotal) }}</strong></div>
                <div v-if="summary.discount > 0n"><span>Discount</span><strong>-{{ money(summary.discount) }}</strong></div>
                <div v-if="withTax"><span>Tax</span><strong>{{ money(summary.tax) }}</strong></div>
            </div>
            <div class="grand"><span>{{ totalLabel }}</span><strong>{{ currencyCode }} {{ money(summary.total) }}</strong></div>
            <p v-if="summary.count < lines.length" class="muted" style="margin: 6px 0 0">{{ lines.length - summary.count }} line(s) are not counted yet: enter a quantity and cost.</p>
            <p v-if="summary.approx" class="muted" style="margin: 6px 0 0">Tax on some saved lines is added when you save.</p>
        </div>
    </div>
</template>

<style scoped>
.line-total { color: var(--navy-900); font-variant-numeric: tabular-nums; }
.totals-box { margin-top: 14px; margin-left: auto; max-width: 420px; padding: 14px 16px; border-radius: var(--radius); background: var(--primary-50); border: 1px solid var(--border); }
.totals-grid > div { display: flex; justify-content: space-between; padding: 3px 0; color: var(--muted); }
.totals-grid strong { color: var(--text); font-variant-numeric: tabular-nums; }
.grand { display: flex; justify-content: space-between; align-items: baseline; margin-top: 8px; padding-top: 10px; border-top: 2px solid var(--primary); font-size: 20px; font-weight: 800; color: var(--navy-900); }
</style>