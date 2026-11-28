<script setup>
import axios from 'axios';
import { Head, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import BaseButton from '../../Components/Common/BaseButton.vue';
import BaseModal from '../../Components/Common/BaseModal.vue';
import MoneyDisplay from '../../Components/Common/MoneyDisplay.vue';
import AppIcon from '../../Components/Common/AppIcon.vue';
import { useUiStore } from '../../Stores/ui';
import { formatQty, humanize } from '../../Utils/format';
import { priceCart } from '../../Utils/pricing';

const props = defineProps({
    warehouses: Array, defaultWarehouse: Number, methods: Array, currency: Object, canDiscount: Boolean, canOverridePrice: Boolean,
    canPickCustomer: Boolean, resumed: Object,
});
const ui = useUiStore();

// ---- cart ---------------------------------------------------------------------------------------
const warehouseId = ref(props.resumed?.warehouse_id ?? props.defaultWarehouse);
const customer = ref(props.resumed?.customer ?? null);
const heldId = ref(props.resumed?.id ?? null);
const cart = ref((props.resumed?.items ?? []).map((i) => ({ ...i, key: `${i.product_id}-${i.variant_id}`, allow_decimal: true })));
const serverQuote = ref(null);
const errors = ref([]);

const items = computed(() => cart.value.map((l) => ({
    product_id: l.product_id, variant_id: l.variant_id || null, quantity: l.quantity,
    unit_price: props.canOverridePrice ? l.unit_price : null, discount: props.canDiscount ? l.discount || null : null,
})));

// Totals come instantly from the browser's own calculation, so typing never waits for the network.
// The server re-checks in the background (shows errors) and confirms the charged total when you press Pay.
const localQuote = computed(() => (cart.value.length ? priceCart(cart.value.map((l) => ({
    quantity: l.quantity, unit_price: props.canOverridePrice ? l.unit_price : l.list_price ?? l.unit_price, discount: props.canDiscount ? l.discount : '', taxes: l.taxes,
}))) : null));
const quote = computed(() => (cart.value.length ? (localQuote.value ?? serverQuote.value) : null));
const lineQuote = (i) => quote.value?.lines?.[i];
const total = computed(() => quote.value?.total ?? '0.0000');
const itemCount = computed(() => cart.value.length);

let quoteTimer = null;
let quoteSeq = 0;
async function fetchQuote() {
    const mine = ++quoteSeq;
    try {
        const { data } = await axios.post('/pos/quote', { warehouse_id: warehouseId.value, items: items.value });
        if (mine === quoteSeq) { serverQuote.value = data; errors.value = []; }
        return data;
    } catch (e) {
        if (mine === quoteSeq) { serverQuote.value = null; errors.value = messages(e); }
        return null;
    }
}
function requote() {
    clearTimeout(quoteTimer);
    if (cart.value.length === 0) {
        ++quoteSeq; // ignore any answer still on its way
        serverQuote.value = null; errors.value = [];
        return;
    }
    quoteTimer = setTimeout(fetchQuote, localQuote.value ? 700 : 150);
}
watch(cart, requote, { deep: true });
watch(warehouseId, () => { search(); requote(); });
if (cart.value.length) requote();

function messages(e) {
    const errs = e.response?.data?.errors;
    if (errs) return Object.values(errs).flat();
    return [e.response?.data?.message ?? 'Something went wrong. Please try again.'];
}

const toQty = (n) => String(Math.round(n * 10000) / 10000);
function addProduct(p, v = null) {
    const key = `${p.id}-${v?.id ?? ''}`;
    const existing = cart.value.find((l) => l.key === key);
    if (existing) {
        existing.quantity = toQty(Number(existing.quantity || 0) + 1);
        return;
    }
    cart.value.push({
        key, product_id: p.id, variant_id: v?.id ?? null, name: v ? `${p.name} · ${v.name}` : p.name, sku: v?.sku || p.sku,
        quantity: '1', unit_price: v?.selling_price ?? p.selling_price, list_price: v?.selling_price ?? p.selling_price, discount: '', allow_decimal: p.allow_decimal, unit: p.unit,
        taxes: p.taxes ?? [], image_url: p.image_url ?? null,
    });
}
function changeQty(line, delta) {
    const next = Number(line.quantity || 0) + delta;
    if (next <= 0) return;
    line.quantity = toQty(next);
}
const removeLine = (i) => cart.value.splice(i, 1);
function clearCart() { cart.value = []; customer.value = null; heldId.value = null; payments.splice(0); }
function confirmClear() {
    if (cart.value.length && window.confirm('Clear the current sale?')) clearCart();
}

// ---- product search -----------------------------------------------------------------------------
const searchInput = ref(null);
const focusSearch = () => nextTick(() => searchInput.value?.focus());
const term = ref('');
const results = ref([]);
const searching = ref(false);
let searchTimer = null;
let searchSeq = 0;
function search() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(async () => {
        const mine = ++searchSeq;
        searching.value = true;
        try {
            const { data } = await axios.get('/products/lookup', { params: { q: term.value, warehouse_id: warehouseId.value }, headers: { Accept: 'application/json' } });
            if (mine === searchSeq) results.value = data.data;
        } catch { if (mine === searchSeq) results.value = []; } finally { if (mine === searchSeq) searching.value = false; }
    }, 120);
}
function onEnter() {
    // a barcode scanner types the code and presses Enter: add the exact match straight away
    const code = term.value.trim();
    const exact = results.value.find((p) => p.barcode === code && !p.has_variants);
    const hit = exact ?? (results.value.length === 1 && !results.value[0].has_variants ? results.value[0] : null);
    if (hit) { addProduct(hit); term.value = ''; search(); focusSearch(); return; }
    const variantHit = results.value.flatMap((p) => (p.variants ?? []).map((v) => [p, v])).find(([, v]) => v.barcode === code);
    if (variantHit) { addProduct(variantHit[0], variantHit[1]); term.value = ''; search(); focusSearch(); }
}
const isOut = (p) => p.track_inventory && Number(p.on_hand) <= 0;
search();

// ---- customer -----------------------------------------------------------------------------------
const customerTerm = ref('');
const customerResults = ref([]);
let customerTimer = null;
function searchCustomers() {
    clearTimeout(customerTimer);
    if (!customerTerm.value.trim()) { customerResults.value = []; return; }
    customerTimer = setTimeout(async () => {
        try { customerResults.value = (await axios.get('/customers/lookup', { params: { q: customerTerm.value }, headers: { Accept: 'application/json' } })).data.data; } catch { customerResults.value = []; }
    }, 250);
}
function pickCustomer(c) { customer.value = c; customerTerm.value = ''; customerResults.value = []; }
const creditAvailable = computed(() => (customer.value ? Math.max(0, num(customer.value.credit_limit) - num(customer.value.balance)) : 0));

const showNewCustomer = ref(false);
const newCustomer = reactive({ name: '', phone: '', address: '', credit_limit: '' });
const newCustomerErrors = ref([]);
const savingCustomer = ref(false);
function openNewCustomer() {
    Object.assign(newCustomer, { name: customerTerm.value.trim(), phone: '', address: '', credit_limit: '' });
    newCustomerErrors.value = []; showNewCustomer.value = true;
}
async function saveNewCustomer() {
    savingCustomer.value = true; newCustomerErrors.value = [];
    try {
        const { data } = await axios.post('/customers', { ...newCustomer, credit_limit: newCustomer.credit_limit || '0' }, { headers: { Accept: 'application/json' } });
        pickCustomer(data.data);
        showNewCustomer.value = false;
        ui.success('Customer added.');
    } catch (e) { newCustomerErrors.value = messages(e); } finally { savingCustomer.value = false; }
}

// ---- hold / resume ------------------------------------------------------------------------------
const showHeld = ref(false);
const held = ref([]);
const heldLoading = ref(false);
const heldError = ref('');
const holding = ref(false);
async function openHeld() {
    showHeld.value = true; heldLoading.value = true; heldError.value = '';
    try {
        held.value = (await axios.get('/pos/held', { headers: { Accept: 'application/json' } })).data.data;
    } catch (e) { heldError.value = messages(e)[0]; } finally { heldLoading.value = false; }
}
async function holdSale() {
    holding.value = true;
    try {
        const { data } = await axios.post('/pos/hold', { warehouse_id: warehouseId.value, customer_id: customer.value?.id ?? null, held_id: heldId.value, items: items.value });
        ui.success(`Sale held as ${data.reference_no}.`);
        clearCart();
    } catch (e) { errors.value = messages(e); } finally { holding.value = false; }
}
async function discard(h) {
    if (!window.confirm(`Discard held sale ${h.reference_no}?`)) return;
    try {
        await axios.delete(`/pos/held/${h.id}`);
        held.value = held.value.filter((x) => x.id !== h.id);
    } catch (e) { heldError.value = messages(e)[0]; }
}

// ---- payment ------------------------------------------------------------------------------------
const showPay = ref(false);
const payments = reactive([]);
const processing = ref(false);
const opening = ref(false);
const done = ref(null);
const payErrors = ref([]);

const num = (v) => Number(v || 0);
const payQuote = ref(null); // the server's confirmed figures for the sale being paid
const payTotal = computed(() => payQuote.value?.total ?? total.value);
const tendered = computed(() => payments.reduce((s, p) => s + num(p.amount), 0));
const difference = computed(() => Math.round((tendered.value - num(payTotal.value)) * 10000) / 10000);
const canPay = computed(() => !!quote.value && errors.value.length === 0);

async function openPay() {
    if (!canPay.value || showPay.value) return;
    clearTimeout(quoteTimer);
    // Open the payment window straight away; the server confirms the total in the background
    // and "Complete sale" waits for that confirmation.
    const localTotal = total.value;
    const method = props.methods?.includes('cash') ? 'cash' : props.methods?.[0];
    payQuote.value = null;
    payments.splice(0, payments.length, { method, amount: localTotal, reference: '' });
    done.value = null; payErrors.value = []; showPay.value = true;
    opening.value = true;
    const confirmed = await fetchQuote();
    opening.value = false;
    if (!confirmed) { showPay.value = false; return; }
    if (payments.length === 1 && payments[0].amount === localTotal) payments[0].amount = confirmed.total;
    payQuote.value = confirmed;
}

const onAccount = computed(() => (difference.value < 0 ? Math.abs(difference.value) : 0));
const newBalance = computed(() => (customer.value ? num(customer.value.balance) + onAccount.value : 0));
const overLimit = computed(() => !!customer.value && onAccount.value > 0 && newBalance.value > num(customer.value.credit_limit));
const canComplete = computed(() => !processing.value && !opening.value && !!payQuote.value && (difference.value >= 0 || (!!customer.value && !overLimit.value)));
const payLater = () => payments.splice(0, payments.length);
const addPayment = () => payments.push({ method: props.methods?.find((m) => m !== 'cash') ?? props.methods?.[0], amount: difference.value < 0 ? String(Math.abs(difference.value)) : '', reference: '' });

// Quick cash buttons: the exact total plus the next round notes above it.
const quickCash = computed(() => {
    const t = num(payTotal.value);
    if (t <= 0) return [];
    const out = new Set();
    for (const step of [10, 50, 100, 500, 1000, 5000]) {
        const v = Math.ceil(t / step) * step;
        if (v > t) out.add(v);
    }
    return [...out].slice(0, 4);
});
function setTender(amount) {
    const p = payments.find((x) => x.method === 'cash') ?? payments[0];
    if (p) p.amount = String(amount);
    else payments.push({ method: 'cash', amount: String(amount), reference: '' });
}

async function completeSale() {
    if (!canComplete.value) return;
    processing.value = true; payErrors.value = [];
    try {
        const { data } = await axios.post('/pos/complete', {
            warehouse_id: warehouseId.value, customer_id: customer.value?.id ?? null, held_id: heldId.value, items: items.value,
            payments: payments.filter((p) => num(p.amount) > 0).map((p) => ({ method: p.method, amount: p.amount, reference: p.reference || null })),
        });
        done.value = data;
        cart.value = []; serverQuote.value = null;
    } catch (e) { payErrors.value = messages(e); } finally { processing.value = false; }
}
function newSale() { showPay.value = false; done.value = null; clearCart(); search(); focusSearch(); }

// ---- keyboard shortcuts: F2 search, F9 pay -------------------------------------------------------
function onKey(e) {
    if (showPay.value || showNewCustomer.value || showHeld.value) return;
    if (e.key === 'F2') { e.preventDefault(); focusSearch(); }
    else if (e.key === 'F9' && canPay.value) { e.preventDefault(); openPay(); }
}
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    clearTimeout(quoteTimer); clearTimeout(searchTimer); clearTimeout(customerTimer);
});
</script>

<template>
    <Head title="Point of sale" />
    <div class="pos">
        <!-- ============ Catalog ============ -->
        <section class="pos-catalog">
            <div class="pos-toolbar">
                <label class="pos-search">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
                    <input ref="searchInput" v-model="term" class="input" placeholder="Scan barcode or search by name / SKU…" aria-label="Search products" autofocus @input="search" @keydown.enter.prevent="onEnter">
                    <kbd>F2</kbd>
                </label>
                <select v-if="warehouses.length > 1" v-model="warehouseId" class="select pos-warehouse" aria-label="Warehouse">
                    <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
                </select>
            </div>

            <div class="pos-grid">
                <template v-if="searching && !results.length">
                    <div v-for="n in 8" :key="`s${n}`" class="card pos-skeleton" />
                </template>

                <article v-for="p in results" :key="p.id" class="card pos-product" :class="{ 'is-out': isOut(p) }">
                    <!-- simple product: the whole card adds it -->
                    <button v-if="!p.has_variants" type="button" class="pos-tile" :aria-label="`Add ${p.name}`" @click="addProduct(p)">
                        <span class="pos-thumb">
                            <img v-if="p.image_url" :src="p.image_url" :alt="p.name" loading="lazy">
                            <span v-else class="pos-initial">{{ p.name.slice(0, 1).toUpperCase() }}</span>
                            <span v-if="isOut(p)" class="pos-badge-out">Out of stock</span>
                        </span>
                        <span class="pos-body">
                            <span class="pos-name">{{ p.name }}</span>
                            <span class="pos-meta">
                                <span class="muted mono pos-sku">{{ p.sku }}</span>
                                <span v-if="p.track_inventory" class="pos-stock" :class="{ low: isOut(p) }">{{ formatQty(p.on_hand) }} {{ p.unit }}</span>
                            </span>
                            <span class="pos-price"><MoneyDisplay :amount="p.selling_price" :currency="currency" /></span>
                        </span>
                    </button>

                    <!-- product with variants: pick a variant -->
                    <div v-else class="pos-tile">
                        <span class="pos-thumb">
                            <img v-if="p.image_url" :src="p.image_url" :alt="p.name" loading="lazy">
                            <span v-else class="pos-initial">{{ p.name.slice(0, 1).toUpperCase() }}</span>
                        </span>
                        <span class="pos-body">
                            <span class="pos-name">{{ p.name }}</span>
                            <span class="muted pos-variant-hint">{{ p.variants.length }} options — choose one</span>
                        </span>
                        <div class="pos-variants">
                            <button v-for="v in p.variants" :key="v.id" type="button" class="pos-variant" :aria-label="`Add ${p.name} ${v.name}`" @click="addProduct(p, v)">
                                <span class="pos-variant-name">{{ v.name }}</span>
                                <span class="pos-variant-price"><MoneyDisplay :amount="v.selling_price ?? p.selling_price" :currency="currency" /></span>
                                <span class="pos-variant-stock muted">{{ formatQty(v.on_hand) }} in stock</span>
                            </button>
                        </div>
                    </div>
                </article>

                <p v-if="!results.length && !searching" class="pos-empty muted">
                    No products found<template v-if="term"> for “{{ term }}”</template>.
                </p>
            </div>
        </section>

        <!-- ============ Cart ============ -->
        <aside class="card pos-cart">
            <header class="pos-cart-head">
                <div class="pos-cart-title">
                    <strong>Current sale</strong>
                    <span v-if="itemCount" class="pos-count">{{ itemCount }}</span>
                </div>
                <div class="pos-head-actions">
                    <button type="button" class="btn btn-ghost btn-sm" @click="openHeld">Held sales</button>
                    <button type="button" class="btn btn-ghost btn-sm" :disabled="!cart.length" @click="confirmClear">Clear</button>
                </div>
            </header>

            <div v-if="canPickCustomer" class="pos-customer">
                <div v-if="customer" class="pos-customer-card">
                    <div style="min-width: 0">
                        <div class="pos-customer-name">{{ customer.name }}</div>
                        <div class="pos-customer-meta muted">
                            Owes <MoneyDisplay :amount="customer.balance" :currency="currency" /> · Credit left <MoneyDisplay :amount="String(creditAvailable)" :currency="currency" />
                        </div>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" aria-label="Remove customer" @click="customer = null"><AppIcon name="x" :size="16" /></button>
                </div>
                <div v-else class="pos-customer-search">
                    <input v-model="customerTerm" class="input" placeholder="Walk-in customer — type to search" aria-label="Customer" @input="searchCustomers">
                    <button type="button" class="btn btn-secondary btn-sm" @click="openNewCustomer"><AppIcon name="plus" :size="14" /> New</button>
                    <div v-if="customerResults.length" class="card pos-customer-results">
                        <button v-for="c in customerResults" :key="c.id" type="button" class="pos-customer-option" @click="pickCustomer(c)">
                            <strong>{{ c.name }}</strong><span class="muted">{{ c.phone }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="pos-lines">
                <div v-if="!cart.length" class="pos-cart-empty">
                    <strong>No items yet</strong>
                    <span class="muted">Scan a barcode or tap a product to start.</span>
                </div>

                <div v-for="(l, i) in cart" :key="l.key" class="pos-line">
                    <span class="pos-line-thumb">
                        <img v-if="l.image_url" :src="l.image_url" :alt="l.name">
                        <span v-else>{{ l.name.slice(0, 1).toUpperCase() }}</span>
                    </span>

                    <div class="pos-line-info">
                        <div class="pos-line-name" :title="l.name">{{ l.name }}</div>
                        <div class="pos-line-sub muted">
                            <span v-if="l.sku" class="mono">{{ l.sku }}</span>
                            <span v-if="!canOverridePrice"><MoneyDisplay :amount="l.unit_price" :currency="currency" /> / {{ l.unit || 'each' }}</span>
                        </div>
                    </div>

                    <div class="pos-line-total">
                        <MoneyDisplay :amount="lineQuote(i)?.line_total ?? '0'" :currency="currency" />
                        <button type="button" class="pos-line-remove" :aria-label="`Remove ${l.name}`" @click="removeLine(i)"><AppIcon name="x" :size="16" /></button>
                    </div>

                    <div class="pos-line-controls">
                        <div class="ctl">
                            <span class="ctl-label">Qty</span>
                            <div class="qty">
                                <button type="button" class="qty-btn" :disabled="Number(l.quantity) <= 1" :aria-label="`Decrease ${l.name}`" @click="changeQty(l, -1)">−</button>
                                <input v-model="l.quantity" class="input qty-input" type="number" min="0" :step="l.allow_decimal ? 'any' : '1'" :aria-label="`Quantity of ${l.name}`">
                                <button type="button" class="qty-btn" :aria-label="`Increase ${l.name}`" @click="changeQty(l, 1)">+</button>
                            </div>
                        </div>
                        <label v-if="canOverridePrice" class="ctl">
                            <span class="ctl-label">Price</span>
                            <input v-model="l.unit_price" class="input ctl-input" type="number" min="0" step="any" :aria-label="`Price of ${l.name}`">
                        </label>
                        <label v-if="canDiscount" class="ctl">
                            <span class="ctl-label">Discount</span>
                            <input v-model="l.discount" class="input ctl-input" type="number" min="0" step="any" placeholder="0" :aria-label="`Discount on ${l.name}`">
                        </label>
                    </div>
                </div>
            </div>

            <div v-if="errors.length" class="pos-errors error-text"><div v-for="(m, i) in errors" :key="i">{{ m }}</div></div>

            <footer class="pos-totals">
                <div class="pos-total-row"><span class="muted">Subtotal</span><MoneyDisplay :amount="quote?.subtotal ?? '0'" :currency="currency" /></div>
                <div v-if="quote && Number(quote.discount_total) > 0" class="pos-total-row pos-discount">
                    <span>Discount</span><span>− <MoneyDisplay :amount="quote.discount_total" :currency="currency" /></span>
                </div>
                <div class="pos-total-row"><span class="muted">Tax</span><MoneyDisplay :amount="quote?.tax_total ?? '0'" :currency="currency" /></div>
                <div class="pos-grand"><span>Total</span><MoneyDisplay :amount="total" :currency="currency" /></div>
                <div class="pos-actions">
                    <BaseButton variant="secondary" :disabled="!cart.length" :loading="holding" @click="holdSale">Hold</BaseButton>
                    <BaseButton class="pos-pay" :disabled="!canPay" @click="openPay">
                        Pay <MoneyDisplay :amount="total" :currency="currency" /> <kbd>F9</kbd>
                    </BaseButton>
                </div>
            </footer>
        </aside>
    </div>

    <!-- ============ Payment ============ -->
    <BaseModal :show="showPay" :title="done ? 'Sale complete' : 'Take payment'" @close="done ? newSale() : (showPay = false)">
        <div v-if="done" class="done">
            <div class="done-icon">✓</div>
            <p class="done-ref"><strong>{{ done.reference_no }}</strong> · <MoneyDisplay :amount="done.total" :currency="currency" /></p>
            <p v-if="Number(done.change_due) > 0" class="done-change">Change <MoneyDisplay :amount="done.change_due" :currency="currency" /></p>
            <p v-if="Number(done.balance_due) > 0">Added to the customer's account: <strong><MoneyDisplay :amount="done.balance_due" :currency="currency" /></strong></p>
        </div>

        <template v-else>
            <div class="pay-total">
                <span>Total due <small v-if="opening" class="pay-confirming">confirming…</small></span>
                <strong><MoneyDisplay :amount="payTotal" :currency="currency" /></strong>
            </div>

            <div v-for="(p, i) in payments" :key="i" class="pay-row">
                <select v-model="p.method" class="select pay-method" :aria-label="`Payment method ${i + 1}`">
                    <option v-for="m in methods" :key="m" :value="m">{{ humanize(m) }}</option>
                </select>
                <input v-model="p.amount" class="input pay-amount" type="number" min="0" step="any" :aria-label="`Payment amount ${i + 1}`">
                <input v-if="p.method !== 'cash'" v-model="p.reference" class="input pay-ref" placeholder="Reference" :aria-label="`Payment reference ${i + 1}`">
                <button type="button" class="btn btn-ghost btn-sm" aria-label="Remove payment" @click="payments.splice(i, 1)"><AppIcon name="x" :size="16" /></button>
            </div>

            <div v-if="quickCash.length" class="pay-quick">
                <button type="button" class="chip" @click="setTender(payTotal)">Exact</button>
                <button v-for="v in quickCash" :key="v" type="button" class="chip" @click="setTender(v)">{{ v.toLocaleString() }}</button>
            </div>

            <div class="pay-links">
                <button type="button" class="btn btn-ghost btn-sm" @click="addPayment">+ Split payment</button>
                <button v-if="customer && payments.length" type="button" class="btn btn-ghost btn-sm" @click="payLater">Sell fully on credit</button>
            </div>

            <div v-if="difference >= 0" class="pay-result"><span>Change</span><strong><MoneyDisplay :amount="difference.toFixed(4)" :currency="currency" /></strong></div>
            <div v-else class="pay-result" :class="customer ? 'account' : 'short'">
                <span>{{ customer ? 'On account' : 'Still to pay' }}</span>
                <strong><MoneyDisplay :amount="Math.abs(difference).toFixed(4)" :currency="currency" /></strong>
            </div>

            <div v-if="onAccount > 0 && customer" class="credit-box" :class="{ bad: overLimit }">
                <div class="credit-title">{{ customer.name }}: on account</div>
                <div class="credit-row"><span>This sale on credit</span><strong><MoneyDisplay :amount="onAccount.toFixed(4)" :currency="currency" /></strong></div>
                <div class="credit-row"><span>Owes already</span><MoneyDisplay :amount="String(num(customer.balance))" :currency="currency" /></div>
                <div class="credit-row"><span>Will owe after this sale</span><strong><MoneyDisplay :amount="newBalance.toFixed(4)" :currency="currency" /></strong></div>
                <div class="credit-row"><span>Credit limit</span><MoneyDisplay :amount="String(num(customer.credit_limit))" :currency="currency" /></div>
                <div v-if="overLimit" class="credit-warn">
                    Over the credit limit by <MoneyDisplay :amount="(newBalance - num(customer.credit_limit)).toFixed(4)" :currency="currency" />. Take more payment now, or raise the limit on the customer's page.
                </div>
            </div>
            <p v-else-if="onAccount > 0 && !customer" class="credit-warn">Choose a customer to leave the rest unpaid. A walk-in customer must pay in full.</p>

            <div v-if="payErrors.length" class="error-text" style="margin-top: 10px"><div v-for="(m, i) in payErrors" :key="i">{{ m }}</div></div>
        </template>

        <template #footer>
            <template v-if="done">
                <a :href="done.receipt_url" target="_blank" rel="noopener" class="btn btn-secondary">Print receipt</a>
                <BaseButton @click="newSale">New sale</BaseButton>
            </template>
            <template v-else>
                <BaseButton variant="secondary" @click="showPay = false">Back</BaseButton>
                <BaseButton :loading="processing" :disabled="!canComplete" @click="completeSale">Complete sale</BaseButton>
            </template>
        </template>
    </BaseModal>

    <!-- ============ New customer ============ -->
    <BaseModal :show="showNewCustomer" title="New customer" @close="showNewCustomer = false">
        <form id="new-customer-form" class="form-grid" @submit.prevent="saveNewCustomer">
            <label class="field">Name *<input v-model="newCustomer.name" class="input" required maxlength="150" autofocus></label>
            <label class="field">Phone<input v-model="newCustomer.phone" class="input" maxlength="30"></label>
            <label class="field">Address<input v-model="newCustomer.address" class="input" maxlength="500"></label>
            <label class="field">Credit limit<input v-model="newCustomer.credit_limit" class="input" type="number" min="0" step="any" placeholder="0 = no credit"></label>
        </form>
        <p class="muted" style="margin-bottom: 0">The credit limit is the most this customer may owe you. Leave it empty or 0 if they must always pay in full.</p>
        <div v-if="newCustomerErrors.length" class="error-text"><div v-for="(m, i) in newCustomerErrors" :key="i">{{ m }}</div></div>
        <template #footer>
            <BaseButton variant="secondary" @click="showNewCustomer = false">Cancel</BaseButton>
            <BaseButton type="submit" form="new-customer-form" :loading="savingCustomer">Save and select</BaseButton>
        </template>
    </BaseModal>

    <!-- ============ Held sales ============ -->
    <BaseModal :show="showHeld" title="Held sales" @close="showHeld = false">
        <p v-if="heldLoading" class="muted">Loading…</p>
        <p v-else-if="heldError" class="error-text">{{ heldError }}</p>
        <p v-else-if="!held.length" class="muted">No sales on hold.</p>
        <div v-for="h in held" :key="h.id" class="held-row">
            <div>
                <strong>{{ h.reference_no }}</strong>
                <div class="muted" style="font-size: 13px">{{ h.items_count }} items · {{ h.customer ?? 'Walk-in' }}</div>
            </div>
            <div class="held-actions">
                <button type="button" class="btn btn-secondary btn-sm" @click="router.visit(`/pos?resume=${h.id}`)">Resume</button>
                <button type="button" class="btn btn-ghost btn-sm" @click="discard(h)">Discard</button>
            </div>
        </div>
        <template #footer><BaseButton variant="secondary" @click="showHeld = false">Close</BaseButton></template>
    </BaseModal>
</template>

<style scoped>
/* ---------- layout ---------- */
.pos { display: grid; grid-template-columns: minmax(0, 1fr) 440px; gap: 20px; align-items: start; }

kbd {
    font: 600 11px/1 ui-monospace, SFMono-Regular, Menlo, monospace; padding: 3px 6px; border-radius: 6px;
    border: 1px solid var(--border, #e5e7eb); border-bottom-width: 2px; background: #fff; color: var(--muted, #6b7280);
}

/* ---------- toolbar ---------- */
.pos-toolbar { display: flex; gap: 10px; margin-bottom: 16px; }
.pos-search { flex: 1; position: relative; display: flex; align-items: center; }
.pos-search svg { position: absolute; left: 12px; color: var(--muted, #6b7280); pointer-events: none; }
.pos-search .input { width: 100%; height: 46px; padding-left: 40px; padding-right: 50px; font-size: 15px; }
.pos-search kbd { position: absolute; right: 12px; }
.pos-warehouse { width: 200px; height: 46px; }

/* ---------- product grid ---------- */
.pos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 14px; }
.pos-product { padding: 0; overflow: hidden; display: flex; transition: box-shadow .15s ease, border-color .15s ease; }
.pos-product:hover { box-shadow: 0 8px 24px rgba(27, 20, 70, .12); border-color: var(--primary, #5b4bff); }
.pos-product.is-out { opacity: .6; }

.pos-tile { display: flex; flex-direction: column; width: 100%; padding: 0; background: none; border: 0; color: inherit; text-align: left; font: inherit; }
button.pos-tile { cursor: pointer; }
button.pos-tile:active { transform: scale(.98); }
button.pos-tile:focus-visible { outline: 2px solid var(--primary, #5b4bff); outline-offset: -2px; }

/* the whole picture is shown on a clean white area, never cropped */
.pos-thumb { position: relative; width: 100%; aspect-ratio: 4 / 3; background: #fff; border-bottom: 1px solid var(--border, #e5e7eb); display: grid; place-items: center; overflow: hidden; }
.pos-thumb img { width: 100%; height: 100%; object-fit: contain; padding: 10px; }
.pos-initial { width: 64px; height: 64px; border-radius: 18px; display: grid; place-items: center; font-size: 28px; font-weight: 800; color: #fff; background: linear-gradient(135deg, #8b7bff, #0ea5a4); }
.pos-badge-out { position: absolute; top: 8px; left: 8px; background: var(--danger, #dc2626); color: #fff; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 999px; }

.pos-body { display: flex; flex-direction: column; gap: 6px; padding: 10px 12px 12px; flex: 1; }
.pos-name {
    font-weight: 700; font-size: 14px; line-height: 1.3; color: var(--navy-900, #1b1446); min-height: 2.6em;
    display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.pos-meta { display: flex; justify-content: space-between; align-items: center; gap: 6px; font-size: 12px; min-width: 0; }
.pos-sku { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pos-stock { flex: none; white-space: nowrap; background: var(--success-bg, #ecfdf5); color: var(--success, #059669); padding: 2px 8px; border-radius: 999px; font-weight: 600; }
.pos-stock.low { background: var(--danger-bg, #fef2f2); color: var(--danger, #dc2626); }
.pos-price { margin-top: auto; font-weight: 800; font-size: 16px; color: var(--primary, #5b4bff); }

.pos-variant-hint { font-size: 12px; }
.pos-variants { display: grid; gap: 6px; padding: 0 12px 12px; }
.pos-variant {
    display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 8px; padding: 8px 10px; text-align: left;
    border: 1px solid var(--border, #e5e7eb); border-radius: 10px; background: var(--primary-50, #f5f3ff); color: inherit; font: inherit; cursor: pointer;
}
.pos-variant:hover { border-color: var(--primary, #5b4bff); }
.pos-variant-name { font-weight: 600; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pos-variant-price { font-weight: 700; font-size: 13px; }
.pos-variant-stock { grid-column: 1 / -1; font-size: 11px; }

.pos-skeleton { height: 240px; border: 0; background: linear-gradient(90deg, #f1f1f4 25%, #e7e7ee 50%, #f1f1f4 75%); background-size: 200% 100%; animation: shimmer 1.2s infinite linear; }
@keyframes shimmer { to { background-position: -200% 0; } }
.pos-empty { grid-column: 1 / -1; text-align: center; padding: 48px 0; }

/* ---------- cart ---------- */
.pos-cart { position: sticky; top: 76px; padding: 0; display: flex; flex-direction: column; max-height: calc(100vh - 96px); overflow: hidden; }
.pos-cart-head { display: flex; justify-content: space-between; align-items: center; padding: 14px 16px; border-bottom: 1px solid var(--border, #e5e7eb); }
.pos-cart-title { display: flex; align-items: center; gap: 8px; font-size: 16px; color: var(--navy-900, #1b1446); }
.pos-count { min-width: 22px; height: 22px; padding: 0 7px; border-radius: 999px; background: var(--primary, #5b4bff); color: #fff; font-size: 12px; font-weight: 700; display: inline-grid; place-items: center; }
.pos-head-actions { display: flex; gap: 4px; }

.pos-customer { padding: 12px 16px; border-bottom: 1px solid var(--border, #e5e7eb); }
.pos-customer-card { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 12px; background: var(--primary-50, #f5f3ff); }
.pos-customer-name { font-weight: 700; color: var(--navy-900, #1b1446); }
.pos-customer-meta { font-size: 12px; }
.pos-customer-search { position: relative; display: flex; gap: 6px; }
.pos-customer-search .input { flex: 1; min-width: 0; }
.pos-customer-results { position: absolute; z-index: 20; left: 0; right: 0; top: calc(100% + 4px); padding: 4px; max-height: 260px; overflow: auto; }
.pos-customer-option { display: flex; justify-content: space-between; gap: 8px; width: 100%; padding: 8px 10px; border: 0; border-radius: 8px; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
.pos-customer-option:hover { background: var(--primary-50, #f5f3ff); }

.pos-lines { flex: 1; overflow-y: auto; min-height: 140px; }
.pos-cart-empty { display: grid; place-items: center; gap: 4px; padding: 40px 20px; text-align: center; }

/* each cart line: name + total on top, Qty | Price | Discount in fixed columns underneath */
.pos-line {
    display: grid; grid-template-columns: 44px minmax(0, 1fr) auto;
    grid-template-areas: "thumb info total" "controls controls controls";
    column-gap: 10px; row-gap: 8px; padding: 12px 16px; border-bottom: 1px solid var(--border, #e5e7eb);
}
.pos-line-thumb { grid-area: thumb; width: 44px; height: 44px; border-radius: 10px; border: 1px solid var(--border, #e5e7eb); background: #fff; display: grid; place-items: center; overflow: hidden; font-weight: 700; color: var(--primary, #5b4bff); }
.pos-line-thumb img { width: 100%; height: 100%; object-fit: contain; }
.pos-line-info { grid-area: info; min-width: 0; }
.pos-line-name { font-weight: 600; line-height: 1.3; color: var(--navy-900, #1b1446); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pos-line-sub { display: flex; gap: 8px; margin-top: 2px; font-size: 12px; white-space: nowrap; overflow: hidden; }
.pos-line-total { grid-area: total; display: flex; align-items: flex-start; gap: 2px; font-weight: 700; white-space: nowrap; color: var(--navy-900, #1b1446); }

.pos-line-controls { grid-area: controls; display: grid; grid-template-columns: 128px repeat(2, minmax(0, 1fr)); gap: 8px; }
.ctl { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.ctl-label { font-size: 11px; font-weight: 600; color: var(--muted, #6b7280); }
.pos-line .input.ctl-input { width: 100%; min-width: 0; height: 38px; padding: 0 10px; text-align: right; font-weight: 600; }
.qty { display: flex; height: 38px; }
.qty-btn { flex: none; width: 36px; height: 38px; border: 1px solid var(--border, #e5e7eb); background: var(--primary-50, #f5f3ff); color: var(--navy-900, #1b1446); font-size: 18px; line-height: 1; cursor: pointer; }
.qty-btn:first-child { border-radius: 10px 0 0 10px; }
.qty-btn:last-child { border-radius: 0 10px 10px 0; }
.qty-btn:hover:not(:disabled) { background: var(--primary, #5b4bff); color: #fff; }
.qty-btn:disabled { opacity: .4; cursor: not-allowed; }
.pos-line .input.qty-input { flex: 1; width: auto; min-width: 0; height: 38px; padding: 0 4px; border-radius: 0; border-left: 0; border-right: 0; text-align: center; font-weight: 700; }
.qty-input, .ctl-input { -moz-appearance: textfield; appearance: textfield; }
.qty-input::-webkit-inner-spin-button, .qty-input::-webkit-outer-spin-button,
.ctl-input::-webkit-inner-spin-button, .ctl-input::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
.pay-confirming { font-size: 12px; opacity: .75; margin-left: 6px; }
.pos-line-remove { flex: none; width: 26px; height: 26px; margin-top: -3px; display: grid; place-items: center; border: 0; border-radius: 8px; background: none; color: var(--danger, #dc2626); cursor: pointer; }
.pos-line-remove:hover { background: var(--danger-bg, #fef2f2); }

.pos-errors { padding: 10px 16px; background: var(--danger-bg, #fef2f2); font-size: 13px; }

.pos-totals { display: grid; gap: 6px; padding: 14px 16px; border-top: 1px solid var(--border, #e5e7eb); background: #fcfcfd; }
.pos-total-row { display: flex; justify-content: space-between; font-size: 14px; }
.pos-discount { color: var(--success, #059669); }
.pos-grand { display: flex; justify-content: space-between; align-items: baseline; margin-top: 4px; padding-top: 10px; border-top: 1px dashed var(--border, #e5e7eb); font-size: 22px; font-weight: 800; color: var(--navy-900, #1b1446); }
.pos-actions { display: grid; grid-template-columns: auto 1fr; gap: 8px; margin-top: 8px; }
.pos-pay { min-height: 50px; font-size: 16px; font-weight: 700; }
.pos-pay kbd { margin-left: 6px; background: rgba(255, 255, 255, .18); border-color: rgba(255, 255, 255, .35); color: #fff; }

/* ---------- payment modal ---------- */
.pay-total { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 14px; padding: 14px 16px; border-radius: 12px; background: var(--navy-900, #1b1446); color: #fff; }
.pay-total strong { font-size: 26px; }
.pay-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.pay-method { width: 130px; flex: none; }
.pay-amount { flex: 1; min-width: 0; }
.pay-ref { width: 130px; flex: none; }
.pay-quick { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 10px; }
.chip { padding: 6px 12px; border: 1px solid var(--border, #e5e7eb); border-radius: 999px; background: #fff; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
.chip:hover { border-color: var(--primary, #5b4bff); color: var(--primary, #5b4bff); }
.pay-links { display: flex; flex-wrap: wrap; gap: 8px; }
.pay-result { display: flex; justify-content: space-between; align-items: baseline; margin-top: 14px; padding: 12px 16px; border-radius: 12px; font-size: 16px; background: var(--success-bg, #ecfdf5); color: var(--success, #059669); }
.pay-result strong { font-size: 22px; }
.pay-result.short { background: var(--danger-bg, #fef2f2); color: var(--danger, #dc2626); }
.pay-result.account { background: var(--primary-50, #f5f3ff); color: var(--navy-900, #1b1446); }

.credit-box { margin-top: 12px; padding: 12px 14px; border-radius: 12px; background: var(--primary-50, #f5f3ff); border: 1px solid var(--border, #e5e7eb); }
.credit-box.bad { background: var(--danger-bg, #fef2f2); border-color: #f3b4b8; }
.credit-title { font-weight: 700; color: var(--navy-900, #1b1446); margin-bottom: 6px; }
.credit-row { display: flex; justify-content: space-between; padding: 2px 0; }
.credit-warn { color: var(--danger, #dc2626); font-weight: 600; margin: 8px 0 0; }

.done { text-align: center; }
.done-icon { width: 56px; height: 56px; margin: 0 auto 10px; border-radius: 50%; display: grid; place-items: center; font-size: 28px; font-weight: 800; background: var(--success-bg, #ecfdf5); color: var(--success, #059669); }
.done-ref { font-size: 18px; margin: 0 0 8px; }
.done-change { font-size: 28px; font-weight: 800; color: var(--navy-900, #1b1446); margin: 8px 0; }

.held-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid var(--border, #e5e7eb); }
.held-actions { display: flex; gap: 6px; flex: none; }

/* ---------- responsive ---------- */
@media (max-width: 1200px) { .pos { grid-template-columns: minmax(0, 1fr) 400px; } }
@media (max-width: 900px) {
    .pos { grid-template-columns: 1fr; }
    .pos-cart { position: static; max-height: none; }
}
@media (max-width: 560px) {
    .pos-toolbar { flex-wrap: wrap; }
    .pos-warehouse { width: 100%; }
    .pos-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .pos-search kbd { display: none; }
    .pay-row { flex-wrap: wrap; }
    .pay-ref { width: 100%; }
}
</style>