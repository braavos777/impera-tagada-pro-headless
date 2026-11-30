if(jQuery('#impera-domain-proxy').length){
    const calculateRelativeTime = function (value, isFuture = false) {
        if (!value) return 'never';

        const date = new Date(value);
        if (isNaN(date.getTime())) return value;

        const seconds = Math.floor((new Date() - date) / 1000);
        const absSeconds = Math.abs(seconds);

        if (absSeconds < 10) return 'Just now';

        const intervals = {
            year: 31536000,
            month: 2592000,
            week: 604800,
            day: 86400,
            hour: 3600,
            minute: 60,
            second: 1
        };

        const rtf = new Intl.RelativeTimeFormat('en', { numeric: 'always' });

        for (const [unit, count] of Object.entries(intervals)) {
            if (absSeconds >= count) {
                const amount = Math.floor(absSeconds / count);

                return rtf.format(isFuture ? amount : -amount, unit);
            }
        }

        return value;
    }
    new Vue({
        el: '#impera-domain-proxy',
        data: {
            rotateMode: null,
            rotateModes: {},
            domains: [],
            activeDomain: null,
            selectedDomains: [],
            notifications: [],
            showLoader: false,
            showAlert: false,
            showModal: false,
            currentDomain: null
        },
        filters: {

            money(value, currencyCode = 'USD') {
                if (!value) return '$0.00';
                return Number(value).toLocaleString('en-US', {
                    style: 'currency',
                    currency: currencyCode
                });
            },
            relativeTime(value) {
                return calculateRelativeTime(value, false);
            },
            futuredTime(value){
                return calculateRelativeTime(value, true);
            }
        },
        computed: {
            countDomain(){
                return this.domains.length
            },
            countNotifications(){
                return this.notifications.length
            },
            selectAll: {
                get() {
                    if (this.domains.length === 0) return false;
                    return this.selectedDomains.length === this.domains.length;
                },
                set(value) {
                    if (value) {
                        this.selectedDomains = this.domains.map(domain => domain.id);
                    } else {

                        this.selectedDomains = [];
                    }
                }
            }
        },
        async created() {
            await this.setRotateMode()
            await this.setDomains()
        },
        mounted(){

        },
        methods: {
            openCreateModal() {
                this.currentDomain = {
                    id: null,
                    domain: null,
                    connection: '',
                    time_limit: null,
                    payment_limit: null,
                    amount_limit: null,
                };
                this.showModal = true;
            },
            openEditModal(domain) {
                // The secret never comes back from the server; an empty
                // connection string keeps the domain and its key.
                this.currentDomain = { ...domain, connection: '', is_active: !!domain.is_active };
                this.showModal = true;
            },
            async saveDomain() {

                try {
                    let result;
                    this.toggleLoader()
                    if (this.currentDomain?.id) {
                        //EDIT
                        result = await this.request('/domain', 'POST', this.currentDomain);
                        this.showNotification('Domain Successfully Updated');
                    } else {
                        //CREATE
                        result = await this.request('/domain', 'PUT', this.currentDomain);
                        this.showNotification('The domain has been successfully created');
                    }

                    this.showModal = false;
                    this.setDomains();

                } catch (error) {
                    this.showNotification(error.message, 'error', 'Error')
                }
                finally {
                    this.toggleLoader()
                }
            },
            deleteDomain(domain){
                this.selectedDomains = [domain.id]
                this.showAlert = true
            },
            async deleteSelected() {
                if (this.selectedDomains.length === 0) {
                    this.showNotification('No Domain Selected', 'info', 'Attention', );
                    return;
                }
                this.showAlert = false
                this.toggleLoader()

                try {

                    const response = await this.request('/domain', 'DELETE', { ids: this.selectedDomains });
                    this.showNotification(response.message, 'success', 'SUCCESS');
                    this.selectedDomains = [];
                    this.setDomains();
                } catch (error) {
                    this.showNotification(error.message, 'error', 'Error')
                }
                finally {
                    this.toggleLoader()
                }
            },
            async updateRotateMode(mode){
                try {
                    this.toggleLoader()
                    const data = {
                        mode
                    }
                    const response = await this.request('/rotate-mode', 'post', data);
                    this.rotateMode = response.mode;
                    this.showNotification('Rotate Mode changed')
                } catch (error) {
                    this.showNotification(error.message, 'error', 'Error')
                }
                finally {
                    this.toggleLoader()
                }
            },
            showNotification(msg = '', type = 'success',  title = 'Success',  time = 5000){
                const id = Date.now() + Math.random().toString(36).substring(2, 11);
                this.notifications.push({
                    id,
                    type,
                    title,
                    msg
                })
                setTimeout(() => {
                    this.notifications = this.notifications.filter(notification => notification.id !== id);
                }, time);
            },
            toggleLoader(){
                this.showLoader = !this.showLoader
            },
            async setDomains() {
                try {
                    const response = await this.request();
                    this.domains = response.domains || [];
                    this.activeDomain = response.activeDomain || null;

                    // The pool can legitimately have no active domain yet.
                    if (response.warning) {
                        this.showNotification(response.warning, 'warning', 'Attention');
                    }
                } catch (error) {
                    // Never fail silently: a swallowed error here used to leave
                    // the screen looking like an empty pool.
                    this.showNotification(error.message, 'error', 'Could not load domains');
                }
            },
            async setRotateMode(){
                try {
                    const response = await this.request('/rotate-mode');
                    this.rotateMode = response.mode;
                    this.rotateModes = response.rotate_modes;
                } catch (error) {
                    this.showNotification(error.message, 'error', 'Could not load the rotation mode');
                }
            },
            async request(endpoint = '/domain', method = 'GET', data = null) {

                const options = {
                    method: method.toUpperCase(),
                    headers: {
                        'X-WP-Nonce': imperaWpApiSettings.nonce
                    },
                    credentials: 'include'
                };

                if (data && ['POST', 'PUT', 'PATCH', 'DELETE'].includes(options.method)) {
                    options.headers['Content-Type'] = 'application/json';
                    options.body = JSON.stringify(data);
                }

                try {

                    const response = await fetch(`${imperaWpApiSettings.baseApiUrl}${endpoint}`, options);

                    const responseData = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        /**
                         * 401/403 here is almost always an expired REST nonce
                         * (a page left open past its 12 hour lifetime), which is
                         * worth saying out loud instead of "Server error: 403".
                         */
                        if (response.status === 401 || response.status === 403) {
                            throw new Error('Your session has expired. Reload the page and try again.');
                        }

                        // Looking for the nested error in details
                        const validationError = this.parseValidationDetails(responseData?.details);

                        // If you find it, we take it, if not, take a standard message from WP or a status
                        const finalMessage = validationError || responseData.message || `Server error: ${response.status}`;

                        throw new Error(finalMessage);
                    }

                    return responseData;

                } catch (error) {
                    //console.error(`Error when querying to ${endpoint}:`, error);
                    //this.showNotification('error', 'Request error', error.message);
                    throw error;
                }
            },
            parseValidationDetails(details) {
                if (!details || typeof details !== 'object') return null;

                try {
                    const firstFieldName = Object.keys(details)[0];
                    if (!firstFieldName) return null;

                    const fieldErrors = details[firstFieldName];

                    if (fieldErrors && typeof fieldErrors === 'object') {

                        let firstErrorMessage = Object.values(fieldErrors)[0];

                        if (typeof firstErrorMessage === 'object'){
                            firstErrorMessage = Object.values(firstErrorMessage)[0];
                            console.log(firstErrorMessage)
                        }
                        return `${firstFieldName}: ${firstErrorMessage}`;
                    }

                } catch (e) {
                    console.error('Validation details parsing error:', e);
                }
                return null;
            },

        }
    })
}
