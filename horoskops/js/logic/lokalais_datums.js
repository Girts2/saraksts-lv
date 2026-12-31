// logic/lokalais_datums.js — kalendāra datums lietotāja laika joslā (YYYY-MM-DD).
// toISOString() dod UTC datumu: Latvijā no pusnakts līdz 02:00 (vasarā 03:00) «šodiena» bija vakardiena.
export function lokalaisDatums(d = new Date()) {
    const p = n => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
