// The same name check as api/moderation.php, so a bad name is caught while
// typing. The list lives in data/blocked-words.json; the server checks again.

const SWAPS = { 4: 'a', '@': 'a', 3: 'e', 1: 'i', '!': 'i', 0: 'o', 5: 's', $: 's', 7: 't' };
// letters that don't split into a plain letter plus an accent
const LETTERS = { ß: 'ss', æ: 'ae', œ: 'oe', ø: 'o', đ: 'd', ð: 'd', ł: 'l', þ: 'th', ı: 'i', ħ: 'h', ĸ: 'k' };

export function normalize(text) {
  return String(text)
    .toLowerCase()
    .replace(/[ßæœøđðłþıħĸ]/g, (c) => LETTERS[c])
    .normalize('NFKD')
    .replace(/\p{Mn}/gu, '')
    .replace(/[4@31!05$7]/g, (c) => SWAPS[c])
    .replace(/[^a-z ]+/g, ' ')
    .replace(/(.)\1+/g, '$1') // "cazzzzo" -> "cazo"
    .replace(/\s+/g, ' ')
    .trim();
}

export function isBlocked(list, text) {
  if (!list) return false;
  const norm = normalize(text);
  const joined = norm.replace(/ /g, '');
  if (list.contains.some((w) => joined.includes(normalize(w)))) return true;
  const words = norm.split(' ');
  return list.words.some((w) => words.includes(normalize(w)));
}

// The same contact check as lwc_is_contact in api/moderation.php: web and
// email addresses, social accounts and phone numbers are not names.
export function isContact(list, text) {
  const raw = String(text);
  if (/[@:/.]/.test(raw)) return true;
  if ((raw.match(/[0-9]/g) || []).length >= 6) return true;
  const t = raw.toLowerCase().normalize('NFKD').replace(/\p{Mn}/gu, '');
  const words = t.split(/[^a-z]+/).filter(Boolean);
  if (list && list.contact.some((w) => words.includes(w))) return true;
  return t.replace(/ /g, '').includes('www') || t.includes('http');
}

// The first problem with a name, as a message code, or null.
export function nameProblem(list, text) {
  if (isBlocked(list, text)) return 'blocked_name';
  if (isContact(list, text)) return 'contact_name';
  return null;
}

export async function loadBlockedWords() {
  try {
    const res = await fetch('data/blocked-words.json');
    return res.ok ? await res.json() : null;
  } catch {
    return null;
  }
}
