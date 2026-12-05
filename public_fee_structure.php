<?php

function thamani_public_fee_structure_defaults(): array
{
    return [
        'year' => '2027',
        'description' => 'Published fees and discounts for Thamani School Kakiri. Amounts are in Uganda Shillings (UGX).',
        'school_fees' => [
            ['name' => 'School fees - Day Scholar', 'amount' => 800000],
            ['name' => 'Boarding fees', 'amount' => 1200000],
            ['name' => 'Admission fee', 'amount' => 50000],
        ],
        'functional_fees' => [
            ['name' => 'ICT & Internet Fee', 'frequency' => 'Termly', 'amount' => 30000],
            ['name' => 'Medical Fee', 'frequency' => 'Termly', 'amount' => 20000],
            ['name' => 'Library Fee', 'frequency' => 'Annual', 'amount' => 20000],
            ['name' => 'Visitors card & identity card', 'frequency' => 'Annual', 'amount' => 20000],
            ['name' => 'Hair cut', 'frequency' => 'Termly', 'amount' => 10000],
        ],
        'discounts' => [
            ['title' => 'Early Bird Discount', 'description' => 'The first 100 students registered by 6 December 2026 receive 10% off 2027 tuition.'],
            ['title' => 'Sibling Discounts', 'description' => '5% discount for the second child and 10% for the third child.'],
            ['title' => 'Founders Scholarship Scheme', 'description' => 'Scholarships support high-performing but needy learners across their years of study, provided they maintain consistent performance.'],
        ],
    ];
}

function thamani_public_fee_structure_load($conn): array
{
    $defaults = thamani_public_fee_structure_defaults();
    $storedJson = thamani_get_setting($conn, 'public_fee_structure_v1', '');
    if ($storedJson === '') {
        return $defaults;
    }

    $stored = json_decode($storedJson, true);
    if (!is_array($stored)) {
        error_log('[Public Fee Structure] Stored fee data is invalid JSON.');
        return $defaults;
    }

    $fees = $defaults;
    if (isset($stored['year']) && is_scalar($stored['year']) && preg_match('/^\d{4}$/', (string)$stored['year'])) {
        $fees['year'] = (string)$stored['year'];
    }
    if (isset($stored['description']) && is_string($stored['description'])) {
        $fees['description'] = $stored['description'];
    }

    foreach (['school_fees', 'functional_fees', 'discounts'] as $group) {
        if (!isset($stored[$group]) || !is_array($stored[$group])) {
            continue;
        }
        foreach ($defaults[$group] as $index => $defaultRow) {
            $storedRow = $stored[$group][$index] ?? null;
            if (!is_array($storedRow)) {
                continue;
            }
            foreach ($defaultRow as $field => $defaultValue) {
                $value = $storedRow[$field] ?? null;
                if ($field === 'amount') {
                    if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int)$value <= 2000000000) {
                        $fees[$group][$index][$field] = (int)$value;
                    }
                } elseif ($field === 'frequency') {
                    if (in_array($value, ['Termly', 'Annual', 'One-time'], true)) {
                        $fees[$group][$index][$field] = $value;
                    }
                } elseif (is_string($value) && trim($value) !== '') {
                    $fees[$group][$index][$field] = trim($value);
                }
            }
        }
    }

    return $fees;
}

function thamani_validate_public_fee_structure(array $input, array &$errors): ?array
{
    $defaults = thamani_public_fee_structure_defaults();
    $fees = $defaults;
    $readText = static function ($value, string $label, int $maxLength, bool $required = true) use (&$errors): string {
        if (!is_string($value)) {
            $errors[] = $label . ' must be text.';
            return '';
        }
        $value = trim($value);
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if (($required && $value === '') || $length > $maxLength) {
            $errors[] = $label . ($length > $maxLength ? ' is too long.' : ' is required.');
        }
        return $value;
    };

    $year = $readText($input['year'] ?? null, 'Fee year', 4);
    if (!preg_match('/^\d{4}$/', $year) || (int)$year < 2020 || (int)$year > 2100) {
        $errors[] = 'Fee year must be a four-digit year between 2020 and 2100.';
    } else {
        $fees['year'] = $year;
    }
    $fees['description'] = $readText($input['description'] ?? null, 'Fee description', 300, false);

    foreach (['school_fees', 'functional_fees'] as $group) {
        $submittedRows = $input[$group] ?? null;
        if (!is_array($submittedRows) || count($submittedRows) !== count($defaults[$group])) {
            $errors[] = 'All fee rows must be submitted.';
            continue;
        }
        foreach ($defaults[$group] as $index => $defaultRow) {
            $submitted = $submittedRows[$index] ?? null;
            if (!is_array($submitted)) {
                $errors[] = 'A fee row is invalid.';
                continue;
            }
            $fees[$group][$index]['name'] = $readText($submitted['name'] ?? null, 'Fee name', 100);
            if ($group === 'functional_fees') {
                $frequency = $submitted['frequency'] ?? null;
                if (!is_string($frequency) || !in_array($frequency, ['Termly', 'Annual', 'One-time'], true)) {
                    $errors[] = 'Select a valid fee frequency.';
                } else {
                    $fees[$group][$index]['frequency'] = $frequency;
                }
            }
            $amount = $submitted['amount'] ?? null;
            if (!is_string($amount) || !ctype_digit($amount) || (float)$amount > 2000000000) {
                $errors[] = 'Fee amounts must be whole numbers from 0 to 2,000,000,000 UGX.';
            } else {
                $fees[$group][$index]['amount'] = (int)$amount;
            }
        }
    }

    $submittedDiscounts = $input['discounts'] ?? null;
    if (!is_array($submittedDiscounts) || count($submittedDiscounts) !== count($defaults['discounts'])) {
        $errors[] = 'All discount and scholarship descriptions must be submitted.';
    } else {
        foreach ($defaults['discounts'] as $index => $defaultRow) {
            $submitted = $submittedDiscounts[$index] ?? null;
            if (!is_array($submitted)) {
                $errors[] = 'A discount or scholarship entry is invalid.';
                continue;
            }
            $fees['discounts'][$index]['title'] = $readText($submitted['title'] ?? null, 'Discount title', 100);
            $fees['discounts'][$index]['description'] = $readText($submitted['description'] ?? null, 'Discount description', 500);
        }
    }

    return $errors ? null : $fees;
}
