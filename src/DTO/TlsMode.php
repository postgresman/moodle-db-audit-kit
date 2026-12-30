<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

enum TlsMode: string
{
    /** Encrypted; certificate chain and host name are verified. */
    case VerifyFull = 'verify-full';

    /** Encrypted; only the certificate chain is verified. PostgreSQL only. */
    case VerifyCa = 'verify-ca';

    /** Encrypted, but the server is not authenticated. */
    case Require = 'require';
}
