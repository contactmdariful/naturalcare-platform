<?php

namespace App\Supa;

/**
 * An error carrying a Postgres SQLSTATE / PostgREST code, rendered exactly
 * the way PostgREST renders it: {"code","message","details","hint"}.
 * Frontend code checks error.code in places (e.g. '23505', 'PGRST116'), and
 * shows error.message to staff, so both are kept faithful.
 */
class PgError extends \RuntimeException
{
    public function __construct(
        public string $pgCode,
        string $message,
        public ?string $details = null,
        public ?string $hint = null,
        public ?int $status = null,
    ) {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        if ($this->status !== null) {
            return $this->status;
        }

        // PostgREST's SQLSTATE -> HTTP mapping
        return match (true) {
            $this->pgCode === '23503', $this->pgCode === '23505' => 409,
            str_starts_with($this->pgCode, '23') => 400,
            $this->pgCode === '42501' => 403,  // insufficient_privilege (RLS)
            $this->pgCode === '42P01', $this->pgCode === '42883' => 404,
            $this->pgCode === 'P0001' => 400,  // RAISE EXCEPTION
            str_starts_with($this->pgCode, '22') => 400,
            str_starts_with($this->pgCode, 'PGRST') => 400,
            default => 400,
        };
    }

    public function toArray(): array
    {
        return ['code' => $this->pgCode, 'details' => $this->details, 'hint' => $this->hint, 'message' => $this->getMessage()];
    }

    /** Translate a MySQL driver error into the SQLSTATE Postgres would have raised. */
    public static function fromQueryException(\Illuminate\Database\QueryException $e, ?string $table = null): self
    {
        $errno = (int) ($e->errorInfo[1] ?? 0);
        $msg = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($errno) {
            1062 => new self('23505', 'duplicate key value violates unique constraint'.self::keyName($msg), self::dupDetails($msg)),
            1451 => new self('23503', 'update or delete on table "'.$table.'" violates foreign key constraint', $msg),
            1452 => new self('23503', 'insert or update on table "'.$table.'" violates foreign key constraint', $msg),
            1048, 1364 => new self('23502', 'null value in column '.self::colName($msg).' of relation "'.$table.'" violates not-null constraint'),
            1406 => new self('22001', 'value too long for type character varying', $msg),
            1264, 1366, 1292 => new self('22P02', 'invalid input syntax', $msg),
            1644 => new self('P0001', $msg),
            default => new self('XX000', $msg),
        };
    }

    private static function keyName(string $msg): string
    {
        return preg_match("/for key '([^']+)'/", $msg, $m) ? ' "'.preg_replace('/^[^.]+\./', '', $m[1]).'"' : '';
    }

    private static function dupDetails(string $msg): ?string
    {
        return preg_match("/Duplicate entry '([^']*)'/", $msg, $m) ? 'Key already exists: ('.$m[1].')' : null;
    }

    private static function colName(string $msg): string
    {
        return preg_match("/'([^']+)'/", $msg, $m) ? '"'.$m[1].'"' : '';
    }
}
