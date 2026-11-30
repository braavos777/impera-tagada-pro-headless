<div id="impera-domain-proxy" class="impera-domain-proxy">

    <div class="impera-container">
        <!-- HEADER -->
        <div class="impera-header">
            <div>
                <h1>🌐 Impera Tagada Headless — Proxy Domains</h1>
            </div>

            <div class="impera-stats">
                <span class="impera-stats-number" id="domainCount" v-cloak>{{ countDomain }}</span>
                <span>Domains</span>
            </div>
        </div>


        <!-- TOOLBAR -->
        <div class="impera-toolbar">

            <!--<input
                type="text"
                class="impera-search"
                placeholder="Search domain..."
            >-->
            <div class="impera-rotation-switcher">

                <button
                    v-for="(name, code) in rotateModes"
                    :key="code"
                    class="impera-switch-btn"
                    :class="{active : code === rotateMode}"
                    @click="updateRotateMode(code)"
                    v-cloak
                >{{name}}</button>
            </div>

            <div class="impera-actions">

                <button @click="openCreateModal" id="addDomain" class="im-btn im-btn-primary">
                    + Add Domain
                </button>

                <button @click="showAlert = true" class="im-btn im-btn-danger">
                    Delete Selected
                </button>

            </div>

        </div>

        <!-- TABLE -->
        <div class="impera-table-wrapper">

            <table class="impera-table">

                <thead>
                    <tr>
                    <th width="50">
                        <input v-model="selectAll" type="checkbox" class="im-checkbox">
                    </th>

                    <th>Domain</th>

                    <th>Shop key</th>

                    <th>Status</th>

                    <!--<th>Rotation</th>-->
                    <th v-if="rotateMode === 'time'" >Time Limit</th>

                    <th v-if="rotateMode === 'payment_limit'" >Payments (Count / Limit)</th>

                    <th v-if="rotateMode === 'amount_limit'" >Amount (Paid / Limit)</th>

                    <th>Currently used</th>

                    <th width="140">Actions</th>
                </tr>
                </thead>

                <tbody>

                    <tr v-for="(domain, index) in domains" :key="domain.id">

                        <td data-label="Select">
                            <input v-model="selectedDomains" :value="domain.id" type="checkbox" class="im-checkbox">
                        </td>

                        <td data-label="Domain">
                            <div class="im-domain" v-cloak>
                                {{domain.domain}}
                            </div>
                        </td>

                        <td data-label="Shop key">
                            <code v-cloak>{{domain.key_id || '—'}}</code>
                            <span v-if="!domain.has_secret" class="im-status im-status-blocked" v-cloak>No secret</span>
                        </td>

                        <td data-label="Status">

                            <span v-if="domain.is_active" class="im-status im-status-active">
                                Active
                            </span>
                            <span v-if="!domain.is_active" class="im-status im-status-blocked">
                                Blocked
                            </span>

                        </td>

                        <!--<td data-label="Rotation">
                            payment_count
                        </td>-->
                        <td v-if="rotateMode === 'time'" data-label="Time" >

                            <div class="im-limit" v-cloak>
                                {{domain.time_limit}} min
                            </div>

                        </td>

                        <td v-if="rotateMode === 'payment_limit'" data-label="Payments" >

                            <div class="im-limit" v-cloak>
                                {{domain.payment_count}} / {{domain.payment_limit}}
                            </div>

                        </td>

                        <td v-if="rotateMode === 'amount_limit'" data-label="Amount">
                            <div class="im-limit" v-cloak>
                                {{domain.amount_paid | money}} / {{domain.amount_limit | money}}
                            </div>
                        </td>

                        <td data-label="Currently Used" v-cloak>
                            <span v-if="activeDomain && domain.id === activeDomain.id">✅</span>
                        </td>

                        <td data-label="Actions">

                            <div class="im-action-buttons">

                                <button @click="openEditModal(domain)"  class="im-btn-icon im-btn-edit">
                                    ✏️
                                </button>

                                <button @click="deleteDomain(domain)" class="im-btn-icon im-btn-delete">
                                    🗑️
                                </button>

                            </div>

                        </td>

                    </tr>

                </tbody>

            </table>

        </div>

        <!-- PAGINATION -->
        <!--<div class="impera-pagination">

            <div class="impera-pagination-info">
                Showing 1 to 10 of 24 domains
            </div>

            <div class="impera-pagination-buttons">

                <button class="impera-page-btn">
                    ←
                </button>

                <button class="impera-page-btn active">
                    1
                </button>

                <button class="impera-page-btn">
                    2
                </button>

                <button class="impera-page-btn">
                    3
                </button>

                <button class="impera-page-btn">
                    →
                </button>

            </div>

        </div>-->

    </div>
    <!--ALERT-->
    <div class="im-alert-overlay" :class="{active: showAlert}" id="deleteAlert">
        <div class="im-alert">
            <div class="im-alert-icon">
                <span>⚠️</span>
            </div>
            <div class="im-alert-title">
                Delete domain(s)?
            </div>
            <div class="im-alert-text">
                This action cannot be undone. Orders paid through a deleted domain lose its key: block the domain instead while they may still be reported.
            </div>
            <div class="im-alert-actions">
                <button @click="showAlert = false" class="im-alert-btn im-alert-btn-cancel" type="button">Cancel</button>

                <button @click="deleteSelected" class="im-alert-btn im-alert-btn-delete" type="button">Delete</button>
            </div>
        </div>
    </div>
    <!--LOADER-->
    <div class="im-loader-overlay" :class="{active: showLoader}" id="imLoader" v-cloak>
        <div class="im-loader-box">
            <div class="im-loader-spinner"></div>
            <div class="im-loader-text">
                Loading...
            </div>
        </div>
    </div>
    <!--NOTIFICATION-->
    <div class="im-notifications" id="imNotifications" >
        <div
            v-for="(notify, index) in notifications"
            class="im-notification"
            :class="[notify.type, { show: notify.id }]"
            :key="index"
        >
            <div class="im-notification-icon">
                <span v-if="notify.type === 'success'">✅</span>
                <span v-if="notify.type === 'error'">❌</span>
                <span v-if="notify.type === 'warning'">⚠️</span>
                <span v-if="notify.type === 'info'">ℹ️</span>
            </div>

            <div class="im-notification-content">
                <div class="im-notification-title">{{notify.title}}</div>
                <div class="im-notification-text">{{notify.msg}}</div>
            </div>
        </div>

    </div>
    <!--MODAL-->
    <div v-if="currentDomain !== null" class="im-alert-overlay" :class="{active: showModal}">

        <div class="im-alert">
            <h3>{{ currentDomain?.id ? 'Edit Domain' : 'Add a new domain' }}</h3>
            <form @submit.prevent="saveDomain" class="impera-domain-form">

                <!-- DOMAIN -->
                <div class="impera-form-group">
                    <label class="impera-label">Domain</label>
                    <input v-model="currentDomain.domain" type="text" class="impera-input" placeholder="proxy.example.com">
                </div>

                <!-- SHOP KEY: issued for this shop on THAT proxy ("Shop keys") -->
                <div class="impera-form-group">
                    <label class="impera-label">Shop key id (issued on this proxy)</label>
                    <input v-model="currentDomain.key_id" type="text" class="impera-input" placeholder="mk_0123456789abcdef" autocomplete="off">
                </div>

                <div class="impera-form-group">
                    <label class="impera-label">Shop key secret</label>
                    <input v-model="currentDomain.secret" type="password" class="impera-input" autocomplete="new-password"
                           :placeholder="currentDomain?.id && currentDomain.has_secret ? 'Saved. Leave empty to keep the current secret.' : 'Shown once when the key is issued'">
                </div>

                <!-- EXPIRATION -->
                <div v-if="rotateMode === 'time'" class="impera-form-group">
                    <label class="impera-label">Time in minutes(Default 180 minutes)</label>
                    <input v-model="currentDomain.time_limit" type="number" class="impera-input" placeholder="180">
                </div>

                <!-- PAYMENT LIMIT -->
                <div v-if="rotateMode === 'payment_limit'" class="impera-form-group">
                    <label class="impera-label">Payment Limit(Default 10)</label>
                    <input v-model="currentDomain.payment_limit" type="number" class="impera-input" placeholder="100">
                </div>

                <!-- AMOUNT LIMIT -->
                <div v-if="rotateMode === 'amount_limit'" class="impera-form-group">
                    <label class="impera-label">Amount Limit(Default $5000)</label>
                    <input v-model="currentDomain.amount_limit" type="number" step="10" class="impera-input" placeholder="5000">
                </div>

                <!-- ACTIVE TOGGLE: a blocked domain leaves the rotation but keeps its key -->
                <div v-if="currentDomain?.id" class="impera-form-group">
                    <label class="impera-label">
                        <input v-model="currentDomain.is_active" type="checkbox" class="im-checkbox">
                        Active domain (in rotation)
                    </label>
                </div>

                <div class="impera-modal-footer">
                    <button type="submit" class="im-btn im-btn-primary">
                        <span class="impera-btn-text">{{ currentDomain?.id ? 'Save' : 'Create' }}</span>
                    </button>
                    <button @click="showModal = false" type="button" class="im-btn im-btn-secondary">
                        Cancel
                    </button>
                </div>

            </form>
        </div>
    </div>
</div>
