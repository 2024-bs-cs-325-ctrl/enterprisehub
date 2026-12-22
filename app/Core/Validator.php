<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Declarative input validation.
 *
 *   $clean = Validator::make($input, [
 *       'email'       => 'required|email|max:150',
 *       'customer_id' => 'required|exists:customers',            // tenant-aware ObjectId
 *       'sku'         => ['required', 'max:40', 'unique:products,sku,' . $id],
 *       'code'        => ['required', 'regex:/^[A-Z0-9-]+$/'],
 *   ]);
 *
 * Returns ONLY the fields named in $rules (mass-assignment protection), with
 * values trimmed and cast (integer/decimal/boolean). Throws ValidationException.
 *
 * exists/unique are tenant-aware: unless the collection is platform-level, the
 * lookup is restricted to the session's tenant — so a user can never reference
 * (or collide with) another company's documents.
 */
final class Validator
{
    public static function make(array $input, array $rules, array $labels = []): array
    {
        $errors = [];
        $clean  = [];

        foreach ($rules as $field => $ruleSet) {
            $ruleSet = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $label = $labels[$field] ?? str_replace('_', ' ', $field);
            $ruleNames = array_map(fn($r) => explode(':', $r, 2)[0], $ruleSet);
            $isNumeric = (bool)array_intersect($ruleNames, ['numeric', 'decimal', 'integer']);
            $value = $input[$field] ?? null;
            if (is_string($value) && !in_array('password', $ruleNames, true)) {
                $value = trim($value);                   // never alter passwords
            }
            $present = !($value === null || $value === '' || $value === []);
            $nullable = in_array('nullable', $ruleSet, true);

            if (!$present) {
                if (in_array('required', $ruleSet, true)) {
                    $errors[$field][] = "The $label field is required.";
                } elseif (array_key_exists($field, $input) || $nullable) {
                    $clean[$field] = in_array('boolean', $ruleSet, true) ? false : null;
                }
                continue;
            }

            foreach ($ruleSet as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $msg = self::check($name, $arg, $value, $label, $input, $field, $isNumeric);
                if ($msg !== null) {
                    $errors[$field][] = $msg;
                    break;                              // first failure per field is enough
                }
                $value = self::cast($name, $value);
            }
            if (!isset($errors[$field])) {
                $clean[$field] = $value;
            }
        }

        if ($errors) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    /**
     * Validate a list of rows (order lines, journal lines…). Errors are keyed
     * "field.index.column" and also summarised under "field".
     * @return list<array>
     */
    public static function rows(mixed $rows, string $field, array $rules, int $min = 1, int $max = 500, array $labels = []): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw ValidationException::field($field, 'Add at least one line.');
        }
        if (count($rows) < $min) {
            throw ValidationException::field($field, $min === 1 ? 'Add at least one line.' : "Add at least $min lines.");
        }
        if (count($rows) > $max) {
            throw ValidationException::field($field, "At most $max lines are allowed.");
        }
        $clean = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            try {
                $clean[] = self::make(is_array($row) ? $row : [], $rules, $labels);
            } catch (ValidationException $e) {
                foreach ($e->errors as $col => $msgs) {
                    $errors["$field.$i.$col"] = $msgs;
                    $errors[$field] ??= ['Line ' . ($i + 1) . ': ' . $msgs[0]];
                }
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    private static function cast(string $rule, mixed $value): mixed
    {
        return match ($rule) {
            'integer' => (int)$value,
            'decimal', 'numeric' => is_string($value) ? $value : (string)$value,
            'boolean' => in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true),
            'email'   => mb_strtolower((string)$value),
            default   => $value,
        };
    }

    private static function check(string $rule, ?string $arg, mixed $value, string $label, array $input, string $field, bool $isNumeric): ?string
    {
        $str = is_scalar($value) ? (string)$value : '';
        switch ($rule) {
            case 'required':
            case 'nullable':
            case 'sometimes':
                return null;
            case 'string':
                return is_string($value) ? null : "The $label must be text.";
            case 'array':
                return is_array($value) ? null : "The $label must be a list.";
            case 'email':
                return filter_var($str, FILTER_VALIDATE_EMAIL) ? null : "The $label must be a valid e-mail address.";
            case 'integer':
                return filter_var($str, FILTER_VALIDATE_INT) !== false ? null : "The $label must be a whole number.";
            case 'numeric':
            case 'decimal':
                return preg_match('/^-?\d{1,13}(\.\d{1,4})?$/', $str) ? null : "The $label must be a number.";
            case 'boolean':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false', 'on', 'off', 'yes', 'no'], true)
                    ? null : "The $label must be yes or no.";
            case 'min':
                if ($isNumeric) {
                    return (float)$str >= (float)$arg ? null : "The $label must be at least $arg.";
                }
                return mb_strlen($str) >= (int)$arg ? null : "The $label must be at least $arg characters.";
            case 'max':
                if ($isNumeric) {
                    return (float)$str <= (float)$arg ? null : "The $label may not be greater than $arg.";
                }
                return mb_strlen($str) <= (int)$arg ? null : "The $label may not exceed $arg characters.";
            case 'gt':
                return (float)$str > (float)$arg ? null : "The $label must be greater than $arg.";
            case 'gte':
                return (float)$str >= (float)$arg ? null : "The $label must be at least $arg.";
            case 'between':
                [$lo, $hi] = explode(',', (string)$arg);
                return ((float)$str >= (float)$lo && (float)$str <= (float)$hi) ? null : "The $label must be between $lo and $hi.";
            case 'in':
                return in_array($str, explode(',', (string)$arg), true) ? null : "The selected $label is invalid.";
            case 'regex':
                return preg_match((string)$arg, $str) ? null : "The $label format is invalid.";
            case 'slug':
                return preg_match('/^[a-z0-9][a-z0-9-]{1,58}[a-z0-9]$/', $str) ? null
                    : "The $label may contain only lowercase letters, numbers and dashes (3–60 characters).";
            case 'date':
                $d = \DateTime::createFromFormat('Y-m-d', $str);
                return ($d && $d->format('Y-m-d') === $str) ? null : "The $label must be a valid date (YYYY-MM-DD).";
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $str) ? null : "The $label must be a valid time (HH:MM).";
            case 'after_or_equal':
                $other = $input[$arg] ?? null;
                return ($other === null || $other === '' || $str >= (string)$other) ? null
                    : "The $label must be on or after the " . str_replace('_', ' ', (string)$arg) . '.';
            case 'confirmed':
                return ($input[$field . '_confirmation'] ?? null) === $value ? null : "The $label confirmation does not match.";
            case 'password':
                $min = (int)Config::get('security.password_min_length', 8);
                if (mb_strlen($str) < $min) {
                    return "The $label must be at least $min characters.";
                }
                if (!preg_match('/[A-Za-z]/', $str) || !preg_match('/\d/', $str)) {
                    return "The $label must contain at least one letter and one number.";
                }
                return null;
            case 'exists':
                return self::exists((string)$arg, $value) ? null : "The selected $label is invalid.";
            case 'unique':
                return self::unique((string)$arg, $value) ? null : "This $label is already in use.";
            default:
                throw new \LogicException("Unknown validation rule: $rule");
        }
    }

    /** Collections without a tenantId (platform-level data). Everything else is tenant-scoped. */
    private const GLOBAL_COLLECTIONS = ['plans', 'permissions', 'platformAdmins', 'tenants', 'loginAttempts', 'counters', 'backups'];

    /**
     * exists:collection[,field] — tenant-aware. Field "id"/"_id" (default)
     * expects a 24-hex ObjectId; an invalid id simply "does not exist".
     */
    private static function exists(string $arg, mixed $value): bool
    {
        [$coll, $field] = array_pad(explode(',', $arg), 2, '_id');
        $filter = self::lookupFilter($coll, trim($field), $value);
        return $filter !== null && Database::instance()->exists($coll, $filter);
    }

    /** unique:collection,field[,ignoreId] — tenant-aware */
    private static function unique(string $arg, mixed $value): bool
    {
        [$coll, $field, $ignore] = array_pad(explode(',', $arg), 3, null);
        $filter = self::lookupFilter($coll, trim((string)$field), $value);
        if ($filter === null) {
            return true;
        }
        if ($ignore !== null && $ignore !== '' && ($ignoreId = Database::id($ignore))) {
            $filter['_id'] = ['$ne' => $ignoreId];
        }
        return !Database::instance()->exists($coll, $filter);
    }

    private static function lookupFilter(string $coll, string $field, mixed $value): ?array
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,63}$/', $field) || str_starts_with($field, '$')) {
            throw new \InvalidArgumentException("Invalid field in validation rule: $field");
        }
        if ($field === 'id' || $field === '_id') {
            $field = '_id';
            $value = Database::id($value);
            if ($value === null) {
                return null;
            }
        } elseif (!is_scalar($value)) {
            return null;                       // never let arrays/objects become query operators
        }
        $filter = [$field => $value];
        if (!in_array($coll, self::GLOBAL_COLLECTIONS, true)) {
            $filter['tenantId'] = TenantContext::tenantId()
                ?? throw new \LogicException("Tenant-scoped validation on '$coll' without a tenant context.");
        }
        return $filter;
    }
}
