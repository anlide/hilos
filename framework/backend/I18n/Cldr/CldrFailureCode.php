<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

/**
 * Specific failure reason for a CLDR release fetch or validation attempt.
 */
enum CldrFailureCode: string
{
    case TransportFailed = 'transport_failed';
    case Timeout = 'timeout';
    case HttpStatus = 'http_status';
    case PackageNotPublished = 'package_not_published';
    case VersionMismatch = 'version_mismatch';
    case InvalidManifest = 'invalid_manifest';
    case UnexpectedTarballUrl = 'unexpected_tarball_url';
    case UnsupportedLicense = 'unsupported_license';
    case ResponseTooLarge = 'response_too_large';
    case ArchiveLimitExceeded = 'archive_limit_exceeded';
    case IntegrityMismatch = 'integrity_mismatch';
    case MalformedArchive = 'malformed_archive';
    case UnsafeArchiveEntry = 'unsafe_archive_entry';
    case MissingRequiredFile = 'missing_required_file';
    case InvalidJson = 'invalid_json';
    case StandEndpointForbidden = 'stand_endpoint_forbidden';
}
