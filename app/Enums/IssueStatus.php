<?php

namespace App\Enums;

enum IssueStatus: string
{
    case Reported = 'reported';
    case UnderReview = 'under_review';
}
