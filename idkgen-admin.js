jQuery(document).ready(function ($) {
    $('.generate-idk').on('click', function () {
        var button = $(this);
        var userId = button.data('userid');

        if (!confirm('Are you sure you want to generate a new IDK for this user?')) return;

        button.prop('disabled', true).text('Generating…');

        $.ajax({
            url:  IDKgen.ajax_url,
            type: 'POST',
            data: {
                action:  'generate_new_idk',
                user_id: userId,
                nonce:   IDKgen.nonce,
            },
            success: function (response) {
                if (response.success) {
                    // Column 5 = Student IDK (1-indexed: ID, Username, Display Name, Role, IDK, Actions)
                    button.closest('tr').find('td:nth-child(5)').text(response.data.new_idk);
                    button.prop('disabled', false).text('Generate New IDK');
                } else {
                    alert('Error: ' + response.data);
                    button.prop('disabled', false).text('Generate New IDK');
                }
            },
            error: function () {
                alert('Request failed. Please try again.');
                button.prop('disabled', false).text('Generate New IDK');
            },
        });
    });
});
