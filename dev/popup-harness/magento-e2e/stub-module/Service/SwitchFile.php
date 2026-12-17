<?php

namespace LocalDev\AplazoStub\Service;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;

/**
 * LOCAL TEST ONLY (BNPL-1664). The kit's switch files: fixed names (localdev_*) directly under var/, written by the
 * test runner and removed here through Magento's filesystem driver. Any other name is refused, so no caller can
 * reach a file outside var/ or one that is not a kit switch.
 */
class SwitchFile
{
    private const NAME = '/^localdev_[a-z0-9_]+(\.inside)?$/D';

    public function __construct(private DirectoryList $directoryList, private File $driver)
    {
    }

    public function path(string $name): string
    {
        if (!preg_match(self::NAME, $name)) {
            throw new \InvalidArgumentException('kit: not a switch file name: ' . $name);
        }

        return $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/' . $name;
    }

    /**
     * Takes the switch for this process only: true for exactly one of several concurrent callers, false when the
     * file is absent or another process took it first. rename() is atomic, unlike the driver's deleteFile(), which
     * also answers true for a file that no longer exists.
     */
    public function claim(string $name): bool
    {
        $path = $this->path($name);
        $taken = $path . '.taken.' . getmypid() . '.' . bin2hex(random_bytes(4));
        try {
            $this->driver->rename($path, $taken);
        } catch (FileSystemException $e) {
            return false;
        }
        $this->delete($taken);

        return true;
    }

    /** Creates the switch (empty) if absent; never fails the caller, like the @touch() it replaces. */
    public function mark(string $name): void
    {
        try {
            $this->driver->touch($this->path($name));
        } catch (FileSystemException $e) {
            // A missing marker only makes a kit wait less observable; the test itself goes on.
        }
    }

    /** Removes the switch if present; never fails the caller. */
    public function remove(string $name): void
    {
        $this->delete($this->path($name));
    }

    private function delete(string $path): void
    {
        try {
            $this->driver->deleteFile($path);
        } catch (FileSystemException $e) {
            // Already gone (older drivers throw for a missing file) or not removable: the kit only cleans up here.
        }
    }
}
