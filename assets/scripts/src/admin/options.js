jQuery(document).ready(function ($) {
  /**
   * Respect WP_POST_REVISIONS: while the toggle is on, the plugin ignores
   * the per-post-type settings, so disable them. The checkbox carries the
   * constant's nature in data-limit: a number disables "Mode" and "number
   * of revisions" (core uses that value); "false" disables everything
   * (mode, number and age) since revisions are off site-wide.
   */
  function respectDisablesInputs() {
    var $respect = $("#simple_revision_control_respect_wp_post_revisions");
    if (!$respect.length || undefined === $respect.data("limit")) {
      return;
    }
    var limit = String($respect.data("limit"));
    var disableAll = "false" === limit;
    var apply = function () {
      var disabled = $respect.is(":checked");
      $('input[type="radio"][name$="_mode"]').each(function () {
        $(this).prop("disabled", disabled);
        $(this).closest("tr").toggleClass("respect-disabled-row", disabled);
        var $numberRow = $(this).closest("tr").next();
        $numberRow.find('input[type="number"]').prop("disabled", disabled);
        $numberRow.toggleClass("respect-disabled-row", disabled);
        if (disableAll) {
          $numberRow.next().find("select").prop("disabled", disabled);
          $numberRow.next().toggleClass("respect-disabled-row", disabled);
        }
      });
    };
    apply();
    $respect.on("change", apply);
  }
  respectDisablesInputs();
});
