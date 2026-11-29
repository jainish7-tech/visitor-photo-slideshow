// Client-side rules. They mirror src/validation.php; the server is authoritative.
const cfg = window.APP_CONFIG;

export const cleanName = (s) => s.replace(/\s+/g, ' ').trim();

export function validateVisitor({ name, last4 }, { requireLast4 = false } = {}) {
  const errors = {};
  const n = cleanName(name);
  if (!n) errors.name = 'Please enter your name.';
  else if (n.length > 60) errors.name = 'Name must be 60 characters or fewer.';

  const digits = last4.trim();
  if (!digits) {
    if (requireLast4) errors.last4 = 'Enter the last 4 digits you used.';
  } else if (!/^\d{4}$/.test(digits)) {
    errors.last4 = 'Enter exactly 4 digits, or leave this blank.';
  }
  return errors;
}

export function validateUpload({ name, last4, files, consent }) {
  const errors = validateVisitor({ name, last4 });
  if (files.length === 0) errors.files = 'Choose at least one photo.';
  if (!consent) errors.consent = 'You must agree before uploading.';
  return errors;
}

const fileKey = (f) => `${f.name}:${f.size}:${f.lastModified}`;

/** Splits newly picked files into accepted ones and human-readable problems. */
export function checkIncomingFiles(existing, incoming) {
  const accepted = [];
  const problems = [];
  const seen = new Set(existing.map(fileKey));
  for (const f of incoming) {
    if (!cfg.allowedTypes.includes(f.type)) {
      problems.push(`"${f.name}" isn't a JPEG, PNG or WebP image.`);
    } else if (f.size > cfg.maxFileMb * 1024 * 1024) {
      problems.push(`"${f.name}" is larger than ${cfg.maxFileMb} MB.`);
    } else if (seen.has(fileKey(f))) {
      continue; // same file picked twice
    } else if (existing.length + accepted.length >= cfg.maxFiles) {
      problems.push(`You can add up to ${cfg.maxFiles} photos at a time.`);
      break;
    } else {
      accepted.push(f);
      seen.add(fileKey(f));
    }
  }
  return { accepted, problems };
}

/** Maps a failed upload response onto form fields (403 = consent missing). */
export function fieldErrorsFromApi(err) {
  if (!err) return {};
  if (err.status === 400 && err.fields) return err.fields;
  if (err.status === 403 && err.code === 'CONSENT_REQUIRED') return { consent: 'You must agree before uploading.' };
  if (err.status === 413) return { files: err.message };
  if (err.status === 415) return { files: 'Only JPEG, PNG or WebP images are allowed.' };
  return {};
}
