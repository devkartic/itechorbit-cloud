/** Render server-verified replies without adding a repeated introductory phrase. */
export function assistantParagraphs(text: string, supported = false): string[] {
  const clean = supported ? text.replace(/\s*\[\d+\](?=\s|$)/g, '').trim() : text;
  const paragraphs = clean
    .split(/\n\s*\n/)
    .map((value) => value.trim())
    .filter(Boolean);
  return paragraphs;
}

export interface AssistantSource {
  title: string;
  url?: string;
}

/** Only absolute public page URLs on this assistant's website can become reference links. */
export function websiteReferenceUrl(
  value: string | undefined,
  websiteOrigin: string | undefined,
  cloudOrigin: string,
): string | undefined {
  if (!value || !websiteOrigin) return undefined;
  try {
    const url = new URL(value);
    const website = new URL(websiteOrigin);
    if (
      url.protocol !== 'https:' ||
      website.protocol !== 'https:' ||
      url.origin !== website.origin ||
      url.username ||
      url.password ||
      url.search ||
      url.hash ||
      (url.origin === cloudOrigin &&
        /^\/organizations\/[^/]+\/chatbots\/[^/]+\/knowledge(?:\/|$)/.test(url.pathname))
    )
      return undefined;
    return url.href;
  } catch {
    return undefined;
  }
}

/** Display one reference per original page; API chunk order/numbering is untouched. */
export function assistantReferences(
  sources: AssistantSource[] | undefined,
  websiteOrigin: string | undefined,
  cloudOrigin: string,
): AssistantSource[] {
  const seen = new Set<string>();
  return (sources || []).flatMap((source) => {
    const url = websiteReferenceUrl(source.url, websiteOrigin, cloudOrigin);
    const key = url || `label:${source.title}`;
    if (seen.has(key)) return [];
    seen.add(key);
    return [{ title: source.title, url }];
  });
}
