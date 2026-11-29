<?php
// Server-side input rules. The browser mirrors these for fast feedback; these are authoritative.
declare(strict_types=1);

const NOT_FOUND_MESSAGE = "We couldn't find photos for that name and number.";

function clean_name(mixed $v): string
{
    return is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', $v)) : '';
}

function normalize_name(string $name): string
{
    if (class_exists('Normalizer')) {
        $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
    }
    return mb_strtolower($name, 'UTF-8');
}

/** @return array{0: array{name: string, last4: ?string}, 1: array<string,string>} [value, errors] */
function validate_visitor(array $in, bool $requireLast4 = false): array
{
    $errors = [];
    $name = clean_name($in['name'] ?? '');
    $len = mb_strlen($name);
    if ($len < 1) {
        $errors['name'] = 'Please enter your name.';
    } elseif ($len > 60) {
        $errors['name'] = 'Name must be 60 characters or fewer.';
    }

    $raw = $in['last4'] ?? '';
    $last4 = is_string($raw) || is_int($raw) ? trim((string) $raw) : '';
    if ($last4 === '') {
        $last4 = null;
        if ($requireLast4) {
            $errors['last4'] = 'Enter the last 4 digits you used.';
        }
    } elseif (!preg_match('/^\d{4}\z/', $last4)) {
        $errors['last4'] = 'Enter exactly 4 digits, or leave this blank.';
    }
    return [['name' => $name, 'last4' => $last4], $errors];
}

function validate_photo_ids(mixed $v, array &$errors): array
{
    $ids = [];
    if (is_array($v) && $v && count($v) <= 200) {
        foreach ($v as $x) {
            if (!is_int($x) && !(is_string($x) && ctype_digit($x))) {
                $ids = [];
                break;
            }
            $ids[] = (int) $x;
        }
    }
    if (!$ids) {
        $errors['photoIds'] = 'Select at least one photo.';
    }
    return array_values(array_unique($ids));
}

/** Normalizes $_FILES['files'] (sent as files[]) into a flat list. */
function uploaded_files(): array
{
    $out = [];
    $f = $_FILES['files'] ?? null;
    if (!$f) {
        return $out;
    }
    foreach (is_array($f['name']) ? array_keys($f['name']) : [0] as $i) {
        $get = fn (string $k) => is_array($f[$k]) ? $f[$k][$i] : $f[$k];
        if ((int) $get('error') === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = ['tmp' => (string) $get('tmp_name'), 'size' => (int) $get('size'), 'error' => (int) $get('error')];
    }
    return $out;
}
