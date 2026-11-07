const destination = document.getElementById('destination');
const newDestination = document.getElementById('new-destination');

if (destination && newDestination) {
    function updateDestinationFields() {
        const adding = destination.value === 'new';
        newDestination.hidden = !adding;
        newDestination.disabled = !adding;
    }

    destination.addEventListener('change', updateDestinationFields);
    updateDestinationFields();
}
