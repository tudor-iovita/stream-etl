<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

interface ClosableLoaderInterface extends LoaderInterface
{
    /**
     * Flush buffers and close any underlying file or network handles.
     */
    public function close(): void;
}
