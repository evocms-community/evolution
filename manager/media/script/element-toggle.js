// Enable/disable buttons in Manage Elements and Modules
jQuery(document).on('click', 'a.element-toggle', function(e) {
  e.preventDefault();
  var btn = jQuery(this);
  var row = btn.closest('.rTableRow, tr');
  var disable = btn.attr('data-disabled') === '1' ? 0 : 1;

  if (btn.data('busy')) {
    return;
  }
  btn.data('busy', true);
  row.fadeTo(100, .5);

  jQuery.ajax({
    url: btn.attr('href'),
    type: 'POST',
    dataType: 'json',
    data: {id: btn.data('id'), toggle_disabled: disable}
  }).done(function(data) {
    if (!data.success) {
      alert(data.message);
      return;
    }
    btn.attr('data-disabled', disable).attr('title', btn.data(disable ? 'enable-title' : 'disable-title'));
    btn.find('i').toggleClass('fa-check-circle-o', !!disable).toggleClass('fa-times-circle-o', !disable);
    row.find('.mainCell > span').toggleClass('disabledPlugin', !!disable);
    row.find('.element-disabled-state').text(disable ? btn.data('yes') : '-');
    if (typeof top.reloadElementsInTree === 'function') {
      top.reloadElementsInTree();
    }
  }).fail(function() {
    alert(btn.data('error'));
  }).always(function() {
    btn.data('busy', false);
    row.fadeTo(100, 1);
  });
});
