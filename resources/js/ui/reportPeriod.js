export function monthDates(month) {
    const [year, number] = month.split('-').map(Number);
    const lastDay = new Date(Date.UTC(year, number, 0)).getUTCDate();
    return { date_from: `${month}-01`, date_to: `${month}-${lastDay}` };
}

export function officeLink(path, params = {}) {
    const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value));
    return `${window.ValleyRuntime?.routes?.office || '/office'}${path}${query.size ? `?${query}` : ''}`;
}
