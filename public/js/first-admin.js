// Schlüssel hinter «#» ins Feld übernehmen und aus der Adresszeile entfernen; ohne Skript lässt er sich einfügen (#36, E54)
(() => {
    const key = decodeURIComponent(location.hash.slice(1));
    const field = document.getElementById('key');
    if (!field || !/^eduksx_ga_[A-Za-z0-9_-]+$/.test(key)) return;
    field.value = key;
    history.replaceState(null, '', location.pathname);
    document.getElementById('code').focus();
})();
