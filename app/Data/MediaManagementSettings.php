<?php

namespace App\Data;

use App\Actions\ProcessConversion;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

final readonly class MediaManagementSettings
{
    public const string REQUIRE_APPROVAL = 'require_approval';

    public const string RECYCLE_BIN = ProcessConversion::RECYCLE_BIN_SETTING;

    public const string RECYCLE_BIN_CLEANUP_DAYS = 'recycle_bin_cleanup_days';

    public const string SKIP_FREE_SPACE_CHECK = 'skip_free_space_check';

    public const string MINIMUM_FREE_SPACE_MB = 'minimum_free_space_mb';

    public const string PRESERVE_FILE_DATE = 'preserve_file_date';

    public const string SET_PERMISSIONS = 'set_permissions';

    public const string CHMOD_FILE = 'chmod_file';

    public const string CHOWN_GROUP = 'chown_group';

    public const string ALLOW_FORCE_REENCODE = 'allow_force_reencode';

    public const int DEFAULT_RECYCLE_BIN_CLEANUP_DAYS = 7;

    public const int DEFAULT_MINIMUM_FREE_SPACE_MB = 100;

    public const string DEFAULT_CHMOD_FILE = '0664';

    public function __construct(
        public bool $recycleBin,
        public int $recycleBinCleanupDays,
        public bool $skipFreeSpaceCheck,
        public int $minimumFreeSpaceMb,
        public bool $preserveFileDate = false,
        public bool $setPermissions = false,
        public string $chmodFile = self::DEFAULT_CHMOD_FILE,
        public ?string $chownGroup = null,
        public bool $requireApproval = false,
        public bool $allowForceReencode = false,
    ) {}

    public static function current(): self
    {
        $values = Setting::query()
            ->whereIn('key', [
                self::REQUIRE_APPROVAL,
                self::RECYCLE_BIN,
                self::RECYCLE_BIN_CLEANUP_DAYS,
                self::SKIP_FREE_SPACE_CHECK,
                self::MINIMUM_FREE_SPACE_MB,
                self::PRESERVE_FILE_DATE,
                self::SET_PERMISSIONS,
                self::CHMOD_FILE,
                self::CHOWN_GROUP,
                self::ALLOW_FORCE_REENCODE,
            ])
            ->pluck('value', 'key');

        $cleanupDays = $values->get(self::RECYCLE_BIN_CLEANUP_DAYS);
        $minimumFreeSpace = $values->get(self::MINIMUM_FREE_SPACE_MB);
        $chmodFile = trim((string) ($values->get(self::CHMOD_FILE) ?? ''));
        $chownGroup = trim((string) ($values->get(self::CHOWN_GROUP) ?? ''));

        return new self(
            recycleBin: $values->get(self::RECYCLE_BIN) === 'enabled',
            recycleBinCleanupDays: is_numeric($cleanupDays)
                ? max(0, (int) $cleanupDays)
                : self::DEFAULT_RECYCLE_BIN_CLEANUP_DAYS,
            skipFreeSpaceCheck: $values->get(self::SKIP_FREE_SPACE_CHECK) === '1',
            minimumFreeSpaceMb: is_numeric($minimumFreeSpace)
                ? max(0, (int) $minimumFreeSpace)
                : self::DEFAULT_MINIMUM_FREE_SPACE_MB,
            preserveFileDate: $values->get(self::PRESERVE_FILE_DATE) === '1',
            setPermissions: $values->get(self::SET_PERMISSIONS) === '1',
            chmodFile: $chmodFile !== '' ? $chmodFile : self::DEFAULT_CHMOD_FILE,
            chownGroup: $chownGroup !== '' ? $chownGroup : null,
            requireApproval: $values->get(self::REQUIRE_APPROVAL) === '1',
            allowForceReencode: $values->get(self::ALLOW_FORCE_REENCODE) === '1',
        );
    }

    public function save(): void
    {
        $chmodFile = trim($this->chmodFile) !== '' ? trim($this->chmodFile) : self::DEFAULT_CHMOD_FILE;
        $chownGroup = $this->chownGroup !== null ? trim($this->chownGroup) : '';

        DB::transaction(function () use ($chmodFile, $chownGroup): void {
            Setting::write(self::REQUIRE_APPROVAL, $this->requireApproval ? '1' : '0');
            Setting::write(self::RECYCLE_BIN, $this->recycleBin ? 'enabled' : 'disabled');
            Setting::write(self::RECYCLE_BIN_CLEANUP_DAYS, (string) $this->recycleBinCleanupDays);
            Setting::write(self::SKIP_FREE_SPACE_CHECK, $this->skipFreeSpaceCheck ? '1' : '0');
            Setting::write(self::MINIMUM_FREE_SPACE_MB, (string) $this->minimumFreeSpaceMb);
            Setting::write(self::PRESERVE_FILE_DATE, $this->preserveFileDate ? '1' : '0');
            Setting::write(self::SET_PERMISSIONS, $this->setPermissions ? '1' : '0');
            Setting::write(self::CHMOD_FILE, $chmodFile);
            Setting::write(self::ALLOW_FORCE_REENCODE, $this->allowForceReencode ? '1' : '0');

            if ($chownGroup !== '') {
                Setting::write(self::CHOWN_GROUP, $chownGroup);
            } else {
                Setting::forget(self::CHOWN_GROUP);
            }
        });
    }

    public function minimumFreeSpaceBytes(): int
    {
        return $this->minimumFreeSpaceMb * 1024 * 1024;
    }

    /**
     * @return array{
     *     requireApproval: bool,
     *     recycleBin: bool,
     *     recycleBinCleanupDays: int,
     *     skipFreeSpaceCheck: bool,
     *     minimumFreeSpaceMb: int,
     *     preserveFileDate: bool,
     *     setPermissions: bool,
     *     chmodFile: string,
     *     chownGroup: string,
     *     allowForceReencode: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'requireApproval' => $this->requireApproval,
            'recycleBin' => $this->recycleBin,
            'recycleBinCleanupDays' => $this->recycleBinCleanupDays,
            'skipFreeSpaceCheck' => $this->skipFreeSpaceCheck,
            'minimumFreeSpaceMb' => $this->minimumFreeSpaceMb,
            'preserveFileDate' => $this->preserveFileDate,
            'setPermissions' => $this->setPermissions,
            'chmodFile' => $this->chmodFile,
            'chownGroup' => $this->chownGroup ?? '',
            'allowForceReencode' => $this->allowForceReencode,
        ];
    }
}
