<?php
declare(strict_types=1);

namespace App\Service;

use FFI;
use Throwable;

/** Opcional. Não inicia comandos externos nem muda a configuração do PHP. */
final class MetricasWindows
{
    private function __construct(private readonly FFI $api) {}

    public static function carregar(): ?self
    {
        if (PHP_OS_FAMILY !== 'Windows' || PHP_INT_SIZE !== 8 || !class_exists(FFI::class)) {
            return null;
        }
        try {
            return new self(FFI::cdef(<<<'C'
                typedef struct {
                    uint32_t cb, PageFaultCount;
                    size_t PeakWorkingSetSize, WorkingSetSize, QuotaPeakPagedPoolUsage, QuotaPagedPoolUsage;
                    size_t QuotaPeakNonPagedPoolUsage, QuotaNonPagedPoolUsage, PagefileUsage, PeakPagefileUsage;
                } PROCESS_MEMORY_COUNTERS;
                typedef struct {
                    uint64_t ReadOperationCount, WriteOperationCount, OtherOperationCount;
                    uint64_t ReadTransferCount, WriteTransferCount, OtherTransferCount;
                } IO_COUNTERS;
                void *GetCurrentProcess(void);
                int K32GetProcessMemoryInfo(void *, PROCESS_MEMORY_COUNTERS *, uint32_t);
                int GetProcessIoCounters(void *, IO_COUNTERS *);
                C, 'kernel32.dll'));
        } catch (Throwable) {
            return null;
        }
    }

    public function ler(): array
    {
        $processo = $this->api->GetCurrentProcess();
        $memoria = $this->api->new('PROCESS_MEMORY_COUNTERS');
        $memoria->cb = FFI::sizeof($memoria);
        $io = $this->api->new('IO_COUNTERS');
        return [
            $this->api->K32GetProcessMemoryInfo($processo, FFI::addr($memoria), $memoria->cb) ? $memoria->WorkingSetSize : null,
            $this->api->GetProcessIoCounters($processo, FFI::addr($io)) ? $io->ReadOperationCount + $io->WriteOperationCount : null,
        ];
    }
}
