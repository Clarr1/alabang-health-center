import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
import surveillanceOverviewCharts from './surveillance-overview';
import reportChart from './report-chart';
import { installFormExperience } from './form-experience';
import formProgress from './form-progress';
import { installFloatingLabels } from './floating-labels';
import queueQrScanner from './queue-qr-scanner';
import Swal from 'sweetalert2';

Alpine.data('patientRegistration', () => ({
    isSubmitting: false,
    isCheckingDuplicates: false,

    showDuplicateWarning() {
        if (this.isCheckingDuplicates) {
            return;
        }

        this.isCheckingDuplicates = true;
        return this.$nextTick(async () => {
            try {
                const result = await Swal.fire({
                    title: 'Possible existing patient records',
                    html: this.$refs.duplicateRecords.innerHTML,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Continue anyway',
                    cancelButtonText: 'Back to details',
                    focusCancel: true,
                    buttonsStyling: false,
                    heightAuto: false,
                    customClass: {
                        popup: 'patient-registration-success',
                        actions: 'vital-signs-confirmation-actions',
                        confirmButton: 'patient-button',
                        cancelButton: 'patient-button',
                    },
                });

                if (result.isConfirmed) {
                    this.isCheckingDuplicates = false;
                    await this.$wire.continueRegistration(true);
                }
            } finally {
                this.isCheckingDuplicates = false;
            }
        });
    },

    async confirmSave(event) {
        if (!this.$wire.showReview) {
            return;
        }

        event.stopImmediatePropagation();
        if (this.isSubmitting) {
            return;
        }

        this.isSubmitting = true;
        try {
            const result = await Swal.fire({
                title: 'Register Patient?',
                text: "Save this patient's information and complete registration?",
                icon: 'success',
                iconColor: '#198754',
                showCancelButton: true,
                confirmButtonText: 'Register patient',
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                await this.$wire.submitRegistration();
            }
        } finally {
            this.isSubmitting = false;
        }
    },

    showSuccess() {
        this.$nextTick(() => Swal.fire({
            title: 'Patient Registered Successfully!',
            text: "The patient's information has been saved successfully.",
            icon: 'success',
            iconColor: '#198754',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true,
            heightAuto: false,
            customClass: {
                popup: 'patient-registration-success',
            },
        }));
    },
}));

Alpine.data('queueQrScanner', queueQrScanner);

Alpine.data('queueManagement', (checkInOpen, scannerOpen) => ({
    checkInOpen,
    scannerOpen,
    isCalling: false,

    async confirmCall(event, queueId, expectedStatus, queueNumber) {
        event.stopImmediatePropagation();
        if (this.isCalling) {
            return;
        }

        this.isCalling = true;
        try {
            const result = await Swal.fire({
                title: 'Call Patient?',
                text: `Call patient for queue #${queueNumber}?`,
                icon: 'success',
                iconColor: '#198754',
                showCancelButton: true,
                confirmButtonText: 'Call Patient',
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                await this.$wire.changeStatus(queueId, expectedStatus, 'Called');
            }
        } finally {
            this.isCalling = false;
        }
    },

    showSuccess({ queueNumber, service }, title = 'Patient Added to Queue!') {
        this.$nextTick(() => Swal.fire({
            title,
            text: `Queue number: ${queueNumber}. Service: ${service}.`,
            icon: 'success',
            iconColor: '#198754',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true,
            heightAuto: false,
            customClass: {
                popup: 'patient-registration-success',
            },
        }));
    },
}));

Alpine.data('vitalSignsForm', () => ({
    isSubmitting: false,

    async confirmSave(event) {
        event.stopImmediatePropagation();
        if (this.isSubmitting) {
            return;
        }

        this.isSubmitting = true;
        try {
            const result = await Swal.fire({
                title: 'Save Vital Signs?',
                text: this.$wire.queueId
                    ? 'Save these vital signs and send this queue visit to its assigned service?'
                    : 'Save these vital signs?',
                icon: 'success',
                iconColor: '#198754',
                showCancelButton: true,
                confirmButtonText: 'Save vital signs',
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                await this.$wire.saveVitalSigns();
            }
        } finally {
            this.isSubmitting = false;
        }
    },

    showSuccess() {
        this.$nextTick(() => Swal.fire({
            title: 'Vital Signs Saved Successfully!',
            text: "The patient's vital signs have been saved successfully.",
            icon: 'success',
            iconColor: '#198754',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true,
            heightAuto: false,
            customClass: {
                popup: 'patient-registration-success',
            },
        }));
    },
}));

Alpine.data('clinicalVisitForm', (service, queueOpen = false) => ({
    service,
    queueOpen,
    historyOpen: false,
    isSubmitting: false,

    async confirmSave(event, action) {
        event.stopImmediatePropagation();
        if (this.isSubmitting) {
            return;
        }

        const confirmations = {
            saveVisit: [`Save ${this.service}?`, `Save this ${this.service} record and complete the queue visit?`, `Save ${this.service}`],
            continueToPrescription: ['Save General Check-up?', 'Save general check-up details and continue to prescription?', 'Save and continue'],
            saveMedicalRecord: ['Complete General Check-up?', 'Save this medical record and complete the visit?', 'Save and complete'],
            finishPrescription: ['Save Prescription Decision?', 'Save the prescription decision for this visit?', 'Save decision'],
        };
        const savesPrescription = ['saveMedicalRecord', 'finishPrescription'].includes(action)
            && this.$wire.prescriptionDecision === 'yes';
        const [title, text, confirmButtonText] = savesPrescription
            ? ['Save Digital Prescription?', 'Save this prescription and finalize the medication instructions?', 'Save prescription']
            : confirmations[action];
        this.isSubmitting = true;
        try {
            const result = await Swal.fire({
                title,
                text,
                icon: 'success',
                iconColor: '#198754',
                showCancelButton: true,
                confirmButtonText,
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                await this.$wire[action]();
            }
        } finally {
            this.isSubmitting = false;
        }
    },

    showSuccess(message) {
        this.$nextTick(() => Swal.fire({
            title: `${this.service} Saved Successfully!`,
            text: message,
            icon: 'success',
            iconColor: '#198754',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true,
            heightAuto: false,
            customClass: {
                popup: 'patient-registration-success',
            },
        }));
    },
}));

Alpine.data('followUpForm', () => ({
    showSuccess() {
        this.$nextTick(() => Swal.fire({
            title: 'Follow-up Check-up Saved Successfully!',
            text: 'The follow-up appointment has been saved successfully.',
            icon: 'success',
            iconColor: '#198754',
            showConfirmButton: false,
            timer: 2000,
            timerProgressBar: true,
            heightAuto: false,
            customClass: {
                popup: 'patient-registration-success',
            },
        }));
    },
}));

Alpine.data('alertEmailConfirmation', () => ({
    isConfirming: false,

    init() {
        return this.$nextTick(() => this.confirmEmail());
    },

    async confirmEmail() {
        if (this.isConfirming) {
            return;
        }

        this.isConfirming = true;
        try {
            const result = await Swal.fire({
                title: this.$refs.title.textContent.trim(),
                html: this.$refs.summary.innerHTML,
                icon: 'success',
                iconColor: '#198754',
                width: '44rem',
                showCancelButton: true,
                confirmButtonText: this.$refs.confirmLabel.textContent.trim(),
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    htmlContainer: 'alert-email-summary',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                await this.$wire.sendAlert();
            } else {
                await this.$wire.cancelEmail();
            }
        } finally {
            this.isConfirming = false;
        }
    },
}));

Alpine.data('formProgress', formProgress);

Alpine.data('surveillanceCharts', surveillanceOverviewCharts);
Alpine.data('reportChart', reportChart);

Alpine.data('logoutConfirmation', () => ({
    isConfirming: false,
    confirmed: false,

    async confirmLogout(event) {
        if (this.confirmed) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        if (this.isConfirming) {
            return;
        }

        this.isConfirming = true;
        try {
            const result = await Swal.fire({
                title: 'Log out?',
                text: 'Are you sure you want to log out of your account?',
                icon: 'question',
                iconColor: '#a33864',
                showCancelButton: true,
                confirmButtonText: 'Log out',
                cancelButtonText: 'Cancel',
                focusCancel: true,
                buttonsStyling: false,
                heightAuto: false,
                customClass: {
                    popup: 'patient-registration-success',
                    actions: 'vital-signs-confirmation-actions',
                    confirmButton: 'patient-button',
                    cancelButton: 'patient-button',
                },
            });

            if (result.isConfirmed) {
                this.confirmed = true;
                this.$el.requestSubmit();
            }
        } finally {
            this.isConfirming = false;
        }
    },
}));

Alpine.data('sidebarNavigation', () => ({
    collapsed: false,
    mobileOpen: false,
    isDesktop: window.innerWidth >= 1024,

    init() {
        try {
            this.collapsed = window.localStorage.getItem('ahc.sidebar.collapsed') === 'true';
        } catch {
            this.collapsed = false;
        }

        this.$watch('collapsed', (value) => {
            try {
                window.localStorage.setItem('ahc.sidebar.collapsed', String(value));
            } catch {
                // Navigation remains usable when browser storage is unavailable.
            }
        });
    },
}));

Alpine.data('bloodPressureMeasurement', (pressure) => ({
    pressure,

    get systolic() {
        return String(this.pressure || '').split('/')[0] || '';
    },

    set systolic(value) {
        const diastolic = this.diastolic;
        this.pressure = value || diastolic ? value + '/' + diastolic : '';
    },

    get diastolic() {
        return String(this.pressure || '').split('/')[1] || '';
    },

    set diastolic(value) {
        const systolic = this.systolic;
        this.pressure = systolic || value ? systolic + '/' + value : '';
    },
}));

Alpine.data('sidebarGroup', () => ({
    open: false,

    init() {
        this.syncActiveGroup();
    },

    syncActiveGroup() {
        this.open = this.$el.dataset.active === 'true';
    },

    toggleGroup() {
        if (this.collapsed && this.isDesktop) {
            this.expandGroup();
            return;
        }

        this.open = !this.open;
    },

    expandGroup(focusFirst = false) {
        if (this.isDesktop) {
            this.collapsed = false;
        }
        this.open = true;

        if (focusFirst) {
            this.$nextTick(() => this.$refs.children.querySelector('a')?.focus());
        }
    },

    closeGroup() {
        this.open = false;
        this.$refs.toggle.focus();
    },
}));

window.Alpine = Alpine;
installFormExperience(Livewire);
installFloatingLabels(Livewire);

if (window.livewireScriptConfig) {
    Livewire.start();
} else {
    Alpine.start();
}
