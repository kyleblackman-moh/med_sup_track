/** Today in Port of Spain, as the page header's date chip shows it ("Tue, 8 Dec 2026"). */
export function today(): string {
    return new Intl.DateTimeFormat('en-GB', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'America/Port_of_Spain',
    }).format(new Date());
}
