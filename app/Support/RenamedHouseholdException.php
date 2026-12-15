<?php

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The requested household number was corrected to $newNumber. Renders as a
 * redirect for GET/HEAD (bootstrap/app.php) and as a plain 404 otherwise.
 */
final class RenamedHouseholdException extends NotFoundHttpException
{
    public function __construct(public readonly string $newNumber)
    {
        parent::__construct('Household number was changed.');
    }
}
