(() => {
    'use strict';

    const PLACEHOLDER = 'Select Airline';
    const CUSTOM_VALUE = '__rr_custom_airline__';
    const CUSTOM_LABEL = 'Other / Custom airline…';
    const CATALOG_URL = 'https://cdn.jsdelivr.net/npm/airline-iata-code@1.0.6/airline_ver_3.json';
    const CACHE_KEY = 'rr_travels_worldwide_airlines_v1';
    const CACHE_TTL = 7 * 24 * 60 * 60 * 1000;
    const MAX_AIRLINE_LENGTH = 191;

    const fallbackRows = [
        ['Aegean Airlines', 'A3'], ['Aer Lingus', 'EI'], ['Aeroflot', 'SU'], ['Aerolineas Argentinas', 'AR'],
        ['Aeromexico', 'AM'], ['Air Algerie', 'AH'], ['Air Arabia', 'G9'], ['Air Astana', 'KC'],
        ['Air Baltic', 'BT'], ['Air Belgium', 'KF'], ['Air Botswana', 'BP'], ['Air Busan', 'BX'],
        ['Air Cairo', 'SM'], ['Air Canada', 'AC'], ['Air Caraibes', 'TX'], ['Air China', 'CA'],
        ['Air Corsica', 'XK'], ['Air Dolomiti', 'EN'], ['Air Europa', 'UX'], ['Air France', 'AF'],
        ['Air Greenland', 'GL'], ['Air India', 'AI'], ['Air India Express', 'IX'], ['Air Macau', 'NX'],
        ['Air Malta', 'KM'], ['Air Mauritius', 'MK'], ['Air Moldova', '9U'], ['Air Montenegro', '4O'],
        ['Air New Zealand', 'NZ'], ['Air Niugini', 'PX'], ['Air North', '4N'], ['Air Peace', 'P4'],
        ['Air Senegal', 'HC'], ['Air Serbia', 'JU'], ['Air Seychelles', 'HM'], ['Air Tahiti', 'VT'],
        ['Air Tahiti Nui', 'TN'], ['Air Tanzania', 'TC'], ['Air Transat', 'TS'], ['Air Vanuatu', 'NF'],
        ['Air Zimbabwe', 'UM'], ['AirAsia', 'AK'], ['AirAsia X', 'D7'], ['Airblue', 'PA'],
        ['Alaska Airlines', 'AS'], ['Allegiant Air', 'G4'], ['All Nippon Airways', 'NH'], ['American Airlines', 'AA'],
        ['Arajet', 'DM'], ['Arik Air', 'W3'], ['Arkia', 'IZ'], ['Asiana Airlines', 'OZ'],
        ['Atlantic Airways', 'RC'], ['Aurigny', 'GR'], ['Austrian Airlines', 'OS'], ['Avelo Airlines', 'XP'],
        ['Avianca', 'AV'], ['Azerbaijan Airlines', 'J2'], ['Azores Airlines', 'S4'], ['Bamboo Airways', 'QH'],
        ['Bangkok Airways', 'PG'], ['Batik Air', 'ID'], ['Biman Bangladesh Airlines', 'BG'], ['Binter Canarias', 'NT'],
        ['British Airways', 'BA'], ['Brussels Airlines', 'SN'], ['Bulgaria Air', 'FB'], ['Caribbean Airlines', 'BW'],
        ['Cathay Pacific', 'CX'], ['Cebu Pacific', '5J'], ['China Airlines', 'CI'], ['China Eastern Airlines', 'MU'],
        ['China Southern Airlines', 'CZ'], ['Condor', 'DE'], ['Copa Airlines', 'CM'], ['Corendon Airlines', 'XC'],
        ['Croatia Airlines', 'OU'], ['Cyprus Airways', 'CY'], ['Delta Air Lines', 'DL'], ['easyJet', 'U2'],
        ['Edelweiss Air', 'WK'], ['EgyptAir', 'MS'], ['EL AL Israel Airlines', 'LY'], ['Emirates', 'EK'],
        ['Ethiopian Airlines', 'ET'], ['Etihad Airways', 'EY'], ['Eurowings', 'EW'], ['EVA Air', 'BR'],
        ['Fiji Airways', 'FJ'], ['Finnair', 'AY'], ['flyadeal', 'F3'], ['flydubai', 'FZ'],
        ['Flynas', 'XY'], ['French bee', 'BF'], ['Garuda Indonesia', 'GA'], ['Georgian Airways', 'A9'],
        ['Gol Linhas Aereas', 'G3'], ['Gulf Air', 'GF'], ['Hainan Airlines', 'HU'], ['Hawaiian Airlines', 'HA'],
        ['HK Express', 'UO'], ['Hong Kong Airlines', 'HX'], ['Iberia', 'IB'], ['Icelandair', 'FI'],
        ['IndiGo', '6E'], ['InterCaribbean Airways', 'JY'], ['ITA Airways', 'AZ'], ['Japan Airlines', 'JL'],
        ['Jeju Air', '7C'], ['Jet2.com', 'LS'], ['JetBlue Airways', 'B6'], ['Jetstar Airways', 'JQ'],
        ['Kenya Airways', 'KQ'], ['KLM Royal Dutch Airlines', 'KL'], ['Korean Air', 'KE'], ['Kuwait Airways', 'KU'],
        ['LATAM Airlines', 'LA'], ['LEVEL', 'IB'], ['Lion Air', 'JT'], ['LOT Polish Airlines', 'LO'],
        ['Lufthansa', 'LH'], ['Luxair', 'LG'], ['Malaysia Airlines', 'MH'], ['Maldivian', 'Q2'],
        ['Middle East Airlines', 'ME'], ['Nile Air', 'NP'], ['Norse Atlantic Airways', 'N0'], ['Norwegian Air Shuttle', 'DY'],
        ['Oman Air', 'WY'], ['Pakistan International Airlines', 'PK'], ['Pegasus Airlines', 'PC'], ['Philippine Airlines', 'PR'],
        ['PLAY', 'OG'], ['Porter Airlines', 'PD'], ['Qantas', 'QF'], ['Qatar Airways', 'QR'],
        ['Royal Air Maroc', 'AT'], ['Royal Brunei Airlines', 'BI'], ['Royal Jordanian', 'RJ'], ['RwandAir', 'WB'],
        ['Ryanair', 'FR'], ['SAS Scandinavian Airlines', 'SK'], ['Saudia', 'SV'], ['Scoot', 'TR'],
        ['Shenzhen Airlines', 'ZH'], ['Singapore Airlines', 'SQ'], ['Sky Airline', 'H2'], ['South African Airways', 'SA'],
        ['Southwest Airlines', 'WN'], ['SpiceJet', 'SG'], ['SriLankan Airlines', 'UL'], ['STARLUX Airlines', 'JX'],
        ['Sun Country Airlines', 'SY'], ['SunExpress', 'XQ'], ['SWISS International Air Lines', 'LX'], ['TAP Air Portugal', 'TP'],
        ['Thai AirAsia', 'FD'], ['Thai Airways', 'TG'], ['Transavia', 'HV'], ['TUI Airways', 'BY'],
        ['Tunisair', 'TU'], ['Turkish Airlines', 'TK'], ['Uganda Airlines', 'UR'], ['Ukraine International Airlines', 'PS'],
        ['United Airlines', 'UA'], ['Uzbekistan Airways', 'HY'], ['Vietnam Airlines', 'VN'], ['Virgin Atlantic', 'VS'],
        ['Virgin Australia', 'VA'], ['Vistara', 'UK'], ['Viva Aerobus', 'VB'], ['Volaris', 'Y4'],
        ['WestJet', 'WS'], ['Wizz Air', 'W6'], ['XiamenAir', 'MF'], ['ZIPAIR', 'ZG']
    ].map(([name, iata]) => ({name, iata}));

    let catalog = fallbackRows;
    let scheduled = false;

    const cleanText = value => String(value ?? '').replace(/\s+/g, ' ').trim();
    const cleanCode = value => cleanText(value).toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 3);
    const cleanName = value => cleanText(value).slice(0, MAX_AIRLINE_LENGTH);

    const normalizeRows = input => {
        const source = Array.isArray(input)
            ? input
            : input && typeof input === 'object'
                ? Object.entries(input).map(([key, value]) => typeof value === 'string' ? {name: value, iata: key} : {...value, __key: key})
                : [];
        const rows = [];

        source.forEach(row => {
            if (typeof row === 'string') {
                const name = cleanName(row);
                if (name) rows.push({name, iata: ''});
                return;
            }
            if (!row || typeof row !== 'object') return;

            const name = cleanName(
                row.name ?? row.airline_name ?? row.airlineName ?? row.airline ?? row.Airline
                ?? row['Airline Name'] ?? row['AIRLINE NAME'] ?? row.Name
            );
            const iata = cleanCode(
                row.iata ?? row.iata_code ?? row.iataCode ?? row.IATA ?? row['IATA Code'] ?? row.__key
            );
            if (name && !['unknown', 'private flight'].includes(name.toLowerCase())) rows.push({name, iata});
        });

        return rows;
    };

    const mergedCatalog = rows => {
        const map = new Map();
        [...fallbackRows, ...rows].forEach(row => {
            const name = cleanName(row.name);
            if (!name) return;
            const key = name.toLocaleLowerCase('en');
            const existing = map.get(key);
            if (!existing || (!existing.iata && row.iata)) map.set(key, {name, iata: cleanCode(row.iata)});
        });
        return [...map.values()].sort((a, b) => a.name.localeCompare(b.name, 'en', {sensitivity: 'base'}));
    };

    const readCache = () => {
        try {
            const cached = JSON.parse(localStorage.getItem(CACHE_KEY) || 'null');
            if (!cached || Date.now() - Number(cached.savedAt || 0) > CACHE_TTL) return null;
            const rows = normalizeRows(cached.rows);
            return rows.length >= 100 ? rows : null;
        } catch (_) {
            return null;
        }
    };

    const saveCache = rows => {
        try {
            localStorage.setItem(CACHE_KEY, JSON.stringify({savedAt: Date.now(), rows}));
        } catch (_) {}
    };

    const isAirlineSelect = select => {
        if (!(select instanceof HTMLSelectElement)) return false;
        const values = [...select.options].map(option => cleanText(option.value || option.textContent));
        if (values.includes(PLACEHOLDER)) return true;
        const containerText = cleanText(select.closest('label, .field, .form-field, .input-group')?.textContent).toLowerCase();
        return containerText.startsWith('airline') && !containerText.startsWith('airline confirmation');
    };

    const appendOption = (fragment, value, label = value) => {
        const option = document.createElement('option');
        option.value = value;
        option.textContent = label;
        fragment.appendChild(option);
    };

    const upgradeSelect = select => {
        if (!isAirlineSelect(select)) return;

        const current = cleanName(select.dataset.rrAirlineValue || select.value);
        const custom = cleanName(select.dataset.rrCustomAirline || '');
        const existing = [...select.options]
            .map(option => ({name: cleanName(option.value), label: cleanText(option.textContent)}))
            .filter(row => row.name && row.name !== PLACEHOLDER && row.name !== CUSTOM_VALUE);
        const combined = mergedCatalog([...catalog, ...existing.map(row => ({name: row.name, iata: ''}))]);
        if (custom && !combined.some(row => row.name.toLowerCase() === custom.toLowerCase())) combined.push({name: custom, iata: ''});

        const hasPegasus = [...select.options].some(option => option.value === 'Pegasus Airlines');
        const hasCustom = [...select.options].some(option => option.value === CUSTOM_VALUE);
        if (hasPegasus && hasCustom && Number(select.dataset.rrAirlineCount || 0) === combined.length) return;

        const fragment = document.createDocumentFragment();
        appendOption(fragment, PLACEHOLDER, PLACEHOLDER);
        combined.sort((a, b) => a.name.localeCompare(b.name, 'en', {sensitivity: 'base'})).forEach(row => {
            appendOption(fragment, row.name, row.iata ? `${row.name} (${row.iata})` : row.name);
        });
        appendOption(fragment, CUSTOM_VALUE, CUSTOM_LABEL);
        select.replaceChildren(fragment);
        select.dataset.rrAirlineCatalog = '1';
        select.dataset.rrAirlineCount = String(combined.length);
        select.title = 'Type the first letters to jump to an airline, or choose Other / Custom airline.';

        const restore = custom || current;
        if (restore && [...select.options].some(option => option.value === restore)) select.value = restore;
        else select.value = PLACEHOLDER;
    };

    const upgradeAll = () => document.querySelectorAll('select').forEach(upgradeSelect);
    const scheduleUpgrade = () => {
        if (scheduled) return;
        scheduled = true;
        window.setTimeout(() => {
            scheduled = false;
            upgradeAll();
        }, 40);
    };

    document.addEventListener('change', event => {
        const select = event.target;
        if (!isAirlineSelect(select)) return;

        if (select.value !== CUSTOM_VALUE) {
            select.dataset.rrAirlineValue = cleanName(select.value);
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        const previous = cleanName(select.dataset.rrAirlineValue || PLACEHOLDER) || PLACEHOLDER;
        const entered = cleanName(window.prompt('Enter the airline name, for example Pegasus Airlines:', '') || '');

        if (!entered || entered === PLACEHOLDER || entered === CUSTOM_LABEL) {
            select.value = previous;
            return;
        }

        select.dataset.rrCustomAirline = entered;
        select.dataset.rrAirlineValue = entered;
        catalog = mergedCatalog([...catalog, {name: entered, iata: ''}]);
        upgradeSelect(select);
        select.value = entered;
        window.setTimeout(() => select.dispatchEvent(new Event('change', {bubbles: true})), 0);
    }, true);

    const loadWorldwideCatalog = async () => {
        const cached = readCache();
        if (cached) {
            catalog = mergedCatalog(cached);
            scheduleUpgrade();
        }

        try {
            const response = await fetch(CATALOG_URL, {mode: 'cors', cache: 'force-cache', credentials: 'omit'});
            if (!response.ok) throw new Error(`Airline catalog HTTP ${response.status}`);
            const rows = normalizeRows(await response.json());
            if (rows.length >= 100) {
                catalog = mergedCatalog(rows);
                saveCache(catalog);
                scheduleUpgrade();
            }
        } catch (_) {
            // The built-in worldwide fallback and custom-airline option remain available.
        }
    };

    new MutationObserver(scheduleUpgrade).observe(document.documentElement, {childList: true, subtree: true});
    scheduleUpgrade();
    loadWorldwideCatalog();
})();
