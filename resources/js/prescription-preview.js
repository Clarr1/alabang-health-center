import Swal from 'sweetalert2';

const notification = document.querySelector('[data-prescription-saved]');

if (notification) {
    notification.removeAttribute('data-prescription-saved');
    Swal.fire({
        title: 'Digital Prescription Saved Successfully!',
        text: 'The prescription has been saved and is ready to preview or print.',
        icon: 'success',
        iconColor: '#198754',
        showConfirmButton: false,
        timer: 2000,
        timerProgressBar: true,
        heightAuto: false,
        customClass: {
            popup: 'prescription-success-modal',
        },
    });
}
