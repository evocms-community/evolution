<?php

namespace EvolutionCMS\Services\ManagerFiles;

use EvolutionCMS\Core;

final class LegacyEvents
{
    public function __construct(private Core $evo, private bool $browser) {}

    public function before(string $operation, array $params): void
    {
        if ($this->browser) {
            $output = $this->invoke('OnBeforeFileBrowser' . ucfirst($operation), $params);
            if (is_array($output) && $output !== []) {
                throw new FileException('PLUGIN_REJECTED', implode("\n", $output));
            }
        }
    }

    public function after(string $operation, array $params): array
    {
        $event = $this->browser ? 'OnFileBrowser' . ucfirst($operation) : ($operation === 'upload' ? 'OnFileManagerUpload' : null);
        if ($event === null) {
            return [];
        }
        try {
            $this->invoke($event, $params);
            return [];
        } catch (\Throwable $error) {
            error_log('ManagerFiles after event: ' . $error->getMessage());
            return ['Файл сохранён, но плагин завершился с ошибкой.'];
        }
    }

    private function invoke(string $event, array $params): mixed
    {
        // Вывод плагина не должен смешиваться с JSON-ответом контроллера.
        $level = ob_get_level();
        ob_start();
        try {
            return $this->evo->invokeEvent($event, $params);
        } finally {
            while (ob_get_level() > $level) {
                if (ob_get_clean() !== '') error_log('ManagerFiles: buffered plugin output for ' . $event);
            }
        }
    }
}
