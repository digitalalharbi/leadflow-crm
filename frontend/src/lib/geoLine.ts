/** Country and region as the customer, the form or the source stated them; a guess from the phone prefix says so. */
export function geoLine(lead: { country?: string | null; region?: string | null; geo_source?: string | null; geo_precision?: string | null }, t: (k: string) => string): string | null {
  const place = [lead.country, lead.region].filter(Boolean).join(' · ')
  if (!place) return null
  const how = [lead.geo_source ? t(`leads.geo.source.${lead.geo_source}`) : null, lead.geo_precision ? t(`leads.geo.precision.${lead.geo_precision}`) : null].filter(Boolean).join('، ')
  return how ? `${place} (${how})` : place
}
