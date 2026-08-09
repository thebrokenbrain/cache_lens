/**
 * @file
 * Client side filtering of the operation list.
 */

((Drupal, once) => {
  /**
   * Filters the operation table as the user types.
   *
   * A request can record well over a thousand operations, and scrolling to
   * find one cache ID is what makes the list unusable. Filtering happens in
   * the browser so it stays instant and needs no request.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.cacheLensOperationFilter = {
    attach(context) {
      once('cache-lens-op-filter', '.cache-lens-op-filter', context).forEach(
        (input) => {
          const table = input
            .closest('details')
            .querySelector('.cache-lens-table--ops');

          if (!table) {
            return;
          }

          const rows = Array.from(table.querySelectorAll('tbody tr'));

          input.addEventListener('input', () => {
            const needle = input.value.trim().toLowerCase();

            rows.forEach((row) => {
              row.hidden =
                needle !== '' &&
                !row.textContent.toLowerCase().includes(needle);
            });
          });
        },
      );
    },
  };
})(Drupal, once);
