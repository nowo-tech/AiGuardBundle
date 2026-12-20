<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataReport;
use Nowo\AiGuardBundle\Domain\PersonalData\PersonalDataSubject;

/**
 * Data subject requests (design section 8; GDPR art. 15, 17, 20): count, export and erase what the bundle holds about
 * an appellant (by contact e-mail: their appeals) or a tenant (appeals, allow entries and decision rows of the
 * tenant). Allow entries created from an erased appeal keep only their HMAC and `source: appeal` (the appeal id is
 * cleared). For a host's own privacy tooling; the console command `nowo:ai-guard:personal-data` uses it too.
 */
interface AiGuardPersonalDataInterface
{
    /**
     * How many rows hold data of the subject.
     */
    public function count(PersonalDataSubject $subject): PersonalDataReport;

    /**
     * The subject's records (appeals) and the counts.
     */
    public function export(PersonalDataSubject $subject): PersonalDataReport;

    /**
     * Deletes the subject's rows; the report holds what was deleted (or detached).
     */
    public function erase(PersonalDataSubject $subject): PersonalDataReport;
}
