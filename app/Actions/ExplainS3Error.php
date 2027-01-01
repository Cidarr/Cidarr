<?php

namespace App\Actions;

use App\Data\S3Settings;
use Aws\Exception\AwsException;
use Illuminate\Support\Str;

final class ExplainS3Error
{
    public function handle(S3Settings $settings, AwsException $error, string $verb, string $subject): string
    {
        if ($error->isConnectionError()) {
            return "Can't reach {$settings->address()}: {$this->connectionProblem($error)}";
        }

        return match ($error->getAwsErrorCode()) {
            'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'Unauthorized', 'InvalidArgument' => 'The storage refused the keys. Check the Access Key ID and the Secret Access Key.', // R2 answers InvalidArgument when the access key has the wrong length
            'NoSuchBucket' => "There is no bucket named {$settings->bucket}. Check the name, and create the bucket first if it does not exist yet.",
            'PermanentRedirect', 'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException' => "The bucket {$settings->bucket} is in another region. Check the region.",
            'AccessDenied' => "This key is not allowed to {$verb} files in {$settings->bucket}. Give it permission to add, read and delete files.",
            default => "The storage could not {$verb} {$subject}: ".($error->getAwsErrorMessage() ?? ($error->getStatusCode() !== null ? "HTTP {$error->getStatusCode()}" : $error->getPrevious()?->getMessage() ?? $error->getMessage())),
        };
    }

    private function connectionProblem(AwsException $error): string
    {
        return Str::of($error->getPrevious()?->getMessage() ?? $error->getMessage())->after('cURL error ')->after(': ')->before(' (see ')->trim()->rtrim('.')->append('.')->toString(); // Guzzle wraps the cURL message as "cURL error 7: Failed to connect … (see https://curl.haxx.se/…)"
    }
}
