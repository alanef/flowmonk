<div x-data="segmentsPage()" x-init="init()">
    <h1>Licence Segments</h1>

    <div class="grid">
        <label>
            Product
            <select x-model="productId" @change="load()">
                <template x-for="p in products" :key="p.id">
                    <option :value="p.id" x-text="p.name + ' (' + p.id + ')'"></option>
                </template>
            </select>
        </label>
        <label>
            Still using the plugin
            <select x-model="seenDays" @change="load()">
                <option value="">Any (no install filter)</option>
                <option value="30">Active install, seen in last 30 days</option>
                <option value="90">Active install, seen in last 90 days</option>
                <option value="365">Active install, seen in last 12 months</option>
            </select>
        </label>
        <div>
            <small x-show="data">
                List snapshot: <span x-text="data?.counts?.snapshot_at || 'never synced'"></span>
                <br>Last licence sync: <span x-text="data?.last_sync?.finished_at || 'never'"></span>
                <br>Installs synced: <span x-text="data?.counts?.installs_synced_at || 'never'"></span>
                <span x-show="data && !data.product.has_api_token"> &middot; no FREEMIUS_TOKEN set for this product</span>
            </small>
        </div>
    </div>

    <div x-show="loading" class="loading-message">Loading segments...</div>
    <div x-show="!loading && error" class="error-state"><p class="error-text" x-text="error"></p></div>

    <section x-show="!loading && data">
        <p><small>Emailable: enabled, not unsubscribed from the list, and allowing marketing (Freemius consent where known).
            Subscribers are linked to Freemius by ID or, failing that, by email.
            "Still using" means an active, not uninstalled site that checked in with Freemius in that time; people who never opted in to Freemius tracking can't be seen.</small></p>
        <div class="table-wrapper">
            <table role="grid">
                <thead>
                    <tr><th>Segment</th><th>Plan</th><th>On list</th><th>Emailable</th><th></th></tr>
                </thead>
                <!-- One tbody per segment: x-for needs a single root element -->
                <template x-for="seg in (data?.counts?.segments || [])" :key="seg.key">
                        <tbody>
                            <tr>
                                <td><strong x-text="seg.label"></strong></td>
                                <td>All</td>
                                <td x-text="seg.total"></td>
                                <td x-text="seg.emailable"></td>
                                <td><button type="button" class="outline small" @click="pick(seg, null)" :disabled="seg.emailable === 0">Sample</button></td>
                            </tr>
                            <template x-for="plan in seg.plans" :key="seg.key + '-' + plan.plan_id">
                                <tr>
                                    <td></td>
                                    <td x-text="plan.plan"></td>
                                    <td x-text="plan.total"></td>
                                    <td x-text="plan.emailable"></td>
                                    <td><button type="button" class="outline small" @click="pick(seg, plan)" :disabled="plan.emailable === 0">Sample</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </template>
            </table>
        </div>
    </section>

    <section x-show="form.segment">
        <h2>New sample: <span x-text="form.label"></span></h2>
        <p x-show="seenDays"><small>Only people with an active install seen in the last <span x-text="seenDays"></span> days.</small></p>
        <p><small>Groups become Listmonk campaign lists named "Name - A", "Name - B"... The hold-out is kept in FlowMonk only and is never a list.</small></p>
        <div class="grid">
            <label>Name <input type="text" x-model="form.name" placeholder="EK pilot 2026-11"></label>
            <label>Groups <input type="number" min="1" max="10" x-model.number="form.groups"></label>
            <label>Group size <input type="number" min="1" x-model.number="form.group_size"></label>
            <label>Hold-out <input type="number" min="0" x-model.number="form.holdout"></label>
            <label>Seed (optional) <input type="number" x-model="form.seed" placeholder="random"></label>
        </div>
        <p><small>Needs <span x-text="form.groups * form.group_size + form.holdout"></span> of <span x-text="form.emailable"></span> emailable.</small></p>
        <button type="button" @click="createSample()" :disabled="saving || !form.name" x-text="saving ? 'Creating...' : 'Create groups'"></button>
        <button type="button" class="secondary outline" @click="form.segment = ''">Cancel</button>
    </section>

    <section x-show="data?.samples?.length">
        <h2>Samples</h2>
        <div class="table-wrapper">
            <table role="grid">
                <thead>
                    <tr><th>Name</th><th>Segment</th><th>Groups</th><th>Hold-out</th><th>Pool</th><th>Seed</th><th>Created</th></tr>
                </thead>
                <tbody>
                    <template x-for="s in data.samples" :key="s.id">
                        <tr>
                            <td x-text="s.name"></td>
                            <td x-text="s.segment + (s.plan_id ? ' / plan ' + s.plan_id : '') + (s.seen_days ? ' / seen ≤' + s.seen_days + 'd' : '')"></td>
                            <td x-text="s.group_count + ' x ' + s.group_size + ' (' + (s.group_lists || '') + ')'"></td>
                            <td x-text="s.holdout_size"></td>
                            <td x-text="s.pool_size"></td>
                            <td x-text="s.seed"></td>
                            <td x-text="s.created_at"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>

    <section x-show="data">
        <h2>Blocklisted by the nightly reconcile</h2>
        <p><small>Active licence holders on the list whose Freemius marketing consent isn't true. Over
            the nightly cap (20 unless LICENCE_BLOCKLIST_CAP is set), none are applied and the run's totals show blocklist_cap_exceeded.</small></p>
        <p x-show="!data?.reconcile_actions?.length"><small>None yet.</small></p>
        <div class="table-wrapper" x-show="data?.reconcile_actions?.length">
            <table role="grid">
                <thead>
                    <tr><th>When</th><th>Email</th><th>Listmonk ID</th><th>Reason</th></tr>
                </thead>
                <tbody>
                    <template x-for="a in (data?.reconcile_actions || [])" :key="a.created_at + '-' + a.listmonk_id">
                        <tr>
                            <td x-text="a.created_at"></td>
                            <td x-text="a.email"></td>
                            <td x-text="a.listmonk_id"></td>
                            <td x-text="a.reason"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>

    <div x-show="message" x-transition class="status-message" :class="messageType" x-text="message"></div>
</div>

<script>
function segmentsPage() {
    return {
        products: [],
        productId: '',
        seenDays: '',
        data: null,
        loading: false,
        saving: false,
        error: '',
        message: '',
        messageType: 'success',
        form: { segment: '', plan_id: '', label: '', emailable: 0, name: '', groups: 2, group_size: 250, holdout: 250, seed: '' },

        async init() {
            const response = await fetch('/api/products');
            const result = await response.json();
            this.products = (result.data || []).filter(p => (p.type || 'freemius') === 'freemius' && p.list_id);
            if (this.products.length) {
                this.productId = this.products[0].id;
                await this.load();
            }
        },

        async load() {
            this.loading = true;
            this.error = '';
            this.form.segment = '';
            try {
                const response = await fetch('/api/segments?product_id=' + encodeURIComponent(this.productId)
                    + '&seen_days=' + encodeURIComponent(this.seenDays));
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Failed to load segments');
                this.data = result;
            } catch (e) {
                this.error = e.message;
            }
            this.loading = false;
        },

        pick(seg, plan) {
            this.form.segment = seg.key;
            this.form.plan_id = plan ? plan.plan_id : '';
            this.form.label = seg.label + (plan ? ' / ' + plan.plan : '');
            this.form.emailable = plan ? plan.emailable : seg.emailable;
        },

        async createSample() {
            this.saving = true;
            try {
                const response = await fetch('/api/segments/sample', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ product_id: this.productId, seen_days: this.seenDays, ...this.form })
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Failed to create sample');
                this.showMessage('Created ' + result.groups.length + ' groups, seed ' + result.seed, 'success');
                await this.load();
            } catch (e) {
                this.showMessage(e.message, 'error');
            }
            this.saving = false;
        },

        showMessage(text, type = 'success') {
            this.message = text;
            this.messageType = type;
            setTimeout(() => {
                this.message = '';
            }, 5000);
        }
    };
}
</script>
