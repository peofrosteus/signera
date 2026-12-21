// Skickar formuläret när ett <select data-autosubmit> ändras (inline-händelser blockeras av CSP).
document.addEventListener('change', function (e) {
    var el = e.target;
    if (el && el.matches && el.matches('select[data-autosubmit]') && el.form) {
        el.form.submit();
    }
});
