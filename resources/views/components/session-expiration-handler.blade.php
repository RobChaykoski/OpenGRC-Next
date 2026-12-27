<script>
    document.addEventListener('livewire:init', () => {
        Livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                // Session expired (CSRF token mismatch) or Unauthorized
                if (response.status === 419 || response.status === 401) {
                    preventDefault();
                    window.location.reload();
                }
            });
        });
    });
</script>
