/**
 * Date formatting helper for Device Monitoring API.
 * Formats a Date object or parseable date string to local time with numeric offset,
 * without milliseconds: Y-m-d\TH:i:sP (e.g. 2026-11-30T10:13:28+05:30 or +00:00 for UTC).
 */
function formatDateTime(input) {
  if (!input) return null;

  const date = input instanceof Date ? input : new Date(input);
  if (isNaN(date.getTime())) return null;

  const pad = (n) => String(n).padStart(2, '0');

  const year = date.getFullYear();
  const month = pad(date.getMonth() + 1);
  const day = pad(date.getDate());
  const hours = pad(date.getHours());
  const minutes = pad(date.getMinutes());
  const seconds = pad(date.getSeconds());

  const offsetMinutes = -date.getTimezoneOffset();
  const sign = offsetMinutes >= 0 ? '+' : '-';
  const offsetHours = pad(Math.floor(Math.abs(offsetMinutes) / 60));
  const offsetMins = pad(Math.abs(offsetMinutes) % 60);

  return `${year}-${month}-${day}T${hours}:${minutes}:${seconds}${sign}${offsetHours}:${offsetMins}`;
}

module.exports = {
  formatDateTime,
};
