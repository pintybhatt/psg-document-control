<?php

namespace App\Http;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class TableSort
{
    /** @param array<string, string|list<string>> $fields Trusted SQL expressions, keyed by the public sort field. */
    public static function apply(EloquentBuilder|Builder $query, Request $request, array $fields, string $message = 'rbacValidation'): bool
    {
        $sort = Validator::make($request->only(['sort_by', 'sort_direction']), [
            'sort_by' => ['required_with:sort_direction', 'string', Rule::in(array_keys($fields))],
            'sort_direction' => ['required_with:sort_by', 'string', Rule::in(['asc', 'desc'])],
        ], array_fill_keys(['required_with', 'string', 'in'], $message))->validate();

        if (! isset($sort['sort_by'])) {
            return false;
        }

        $query->reorder();
        $direction = $sort['sort_direction'] === 'desc' ? 'DESC' : 'ASC';
        foreach ((array) $fields[$sort['sort_by']] as $expression) {
            $query->orderByRaw("CASE WHEN ({$expression}) IS NULL THEN 1 ELSE 0 END")
                ->orderByRaw("({$expression}) {$direction}");
        }

        return true;
    }

    /** @return list<string> */
    public static function identifier(string $value, string $driver): array
    {
        if ($driver === 'sqlite') {
            $prefix = "RTRIM({$value}, '0123456789')";
            $digits = "LTRIM(SUBSTR({$value}, LENGTH({$prefix}) + 1), '0')";
        } else {
            $prefix = "REGEXP_REPLACE({$value}, '[0-9]+$', '')";
            $digits = "TRIM(LEADING '0' FROM SUBSTR({$value}, CHAR_LENGTH({$prefix}) + 1))";
        }

        return [$prefix, "LENGTH({$digits})", $digits];
    }

    public static function localizedText(string $english, string $lao, bool $isLao): string
    {
        return $isLao ? "COALESCE(NULLIF({$lao}, ''), NULLIF({$english}, ''))" : "NULLIF({$english}, '')";
    }

    public static function documentStatus(string $column): string
    {
        return "CASE {$column} WHEN 'draft' THEN 0 WHEN 'received' THEN 1 WHEN 'registered' THEN 1 WHEN 'current' THEN 1 WHEN 'assigned' THEN 2 WHEN 'dispatched' THEN 2 WHEN 'superseded' THEN 2 WHEN 'in_progress' THEN 3 WHEN 'delivered' THEN 3 WHEN 'obsolete' THEN 3 WHEN 'responded' THEN 4 WHEN 'archived' THEN 4 WHEN 'closed' THEN 5 END";
    }

    public static function departmentName(string $documentTable, bool $lao): string
    {
        $name = self::localizedText('dept.name_en', 'dept.name_lo', $lao);

        return "(SELECT {$name} FROM document_security_profiles p JOIN departments dept ON dept.id = p.department_id WHERE p.id = {$documentTable}.profile_id)";
    }
}
