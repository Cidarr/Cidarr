<?php

namespace App\Actions;

use App\Data\EncodingSettings;
use App\Data\HardwareEncoder;
use App\Enums\GraphicsCardVendor;
use App\Enums\HardwareAcceleration;
use App\Models\Profile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

final readonly class ListHardwareEncoders
{
    /**
     * @return Collection<int, array{value: string, label: string, hint: string, available: bool}>
     */
    public function handle(): Collection
    {
        $detected = $this->renderDevices()->concat($this->nvidiaCards());

        return $detected->concat($this->savedEncoders()->whereNotIn('value', $detected->pluck('value')))->values();
    }

    /**
     * @return Collection<int, array{value: string, label: string, hint: string, available: bool}>
     */
    private function renderDevices(): Collection
    {
        return $this->files(config()->string('cidarr.devices').'/dri/renderD*')
            ->flatMap(fn (string $device): array => match (GraphicsCardVendor::ofRenderDevice($device)) {
                GraphicsCardVendor::Amd => [$this->option(HardwareAcceleration::Vaapi, $device, 'AMD graphics card')],
                GraphicsCardVendor::Intel => [
                    $this->option(HardwareAcceleration::Qsv, $device, 'Intel graphics'),
                    $this->option(HardwareAcceleration::Vaapi, $device, 'Intel graphics'),
                ],
                GraphicsCardVendor::Nvidia => [], // NVIDIA cards only encode through NVENC
                null => [$this->option(HardwareAcceleration::Vaapi, $device, 'Graphics card')],
            });
    }

    /**
     * @return Collection<int, array{value: string, label: string, hint: string, available: bool}>
     */
    private function nvidiaCards(): Collection
    {
        // a container with only the second card has /dev/nvidia1, but CUDA still counts from 0
        return $this->files(config()->string('cidarr.devices').'/nvidia[0-9]*')
            ->map(fn (string $device, int $index): array => $this->option(HardwareAcceleration::Nvenc, (string) $index, 'NVIDIA graphics card', $device));
    }

    /**
     * @return Collection<int, array{value: string, label: string, hint: string, available: bool}>
     */
    private function savedEncoders(): Collection
    {
        return Profile::query()->whereNotNull('hardware_encoder')->pluck('hardware_encoder')
            ->prepend(EncodingSettings::current()->hardwareEncoder)
            ->unique()
            ->map(fn (?string $value): ?HardwareEncoder => HardwareEncoder::fromString($value))
            ->filter()
            ->map(fn (HardwareEncoder $encoder): array => [
                ...$this->option($encoder->acceleration, $encoder->device, 'Graphics card'),
                'hint' => 'Not found',
                'available' => false,
            ]);
    }

    /**
     * @return Collection<int, string>
     */
    private function files(string $pattern): Collection
    {
        return collect(File::glob($pattern))->sort(SORT_NATURAL)->values();
    }

    /**
     * @return array{value: string, label: string, hint: string, available: bool}
     */
    private function option(HardwareAcceleration $acceleration, string $device, string $card, ?string $hint = null): array
    {
        $encoder = new HardwareEncoder($acceleration, $device);

        return [
            'value' => $encoder->toString(),
            'label' => "{$card} ({$encoder->label()})",
            'hint' => $hint ?? $device,
            'available' => true,
        ];
    }
}
