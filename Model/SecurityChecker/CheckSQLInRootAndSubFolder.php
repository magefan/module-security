<?php
/**
 * Copyright © Magefan (support@magefan.com). All rights reserved.
 * Please visit Magefan.com for license details (https://magefan.com/end-user-license-agreement).
 */

declare(strict_types=1);

namespace Magefan\Security\Model\SecurityChecker;

use Magefan\Security\Model\ExcludedPathChecker;
use Magefan\Security\Model\SecurityStatusCacheFactory;
use Magefan\Security\Api\SecurityCheckerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Io\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Exception;

class CheckSQLInRootAndSubFolder extends AbstractChecker
{

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var File
     */
    private $file;

    /**
     * @var mixed|null
     */
    private $position;

    /**
     * @var array
     */
    protected $details = [];

    /**
     * @var Json
     */
    private $json;

    /**
     * @var SecurityStatusCacheFactory
     */
    private $securityStatusCacheFactory;

    /**
     * @var ExcludedPathChecker
     */
    private $excludedPathChecker;

    /**
     * @var string[]
     */
    private $exclude = [
        'vendor/laminas/laminas-db/',
        'vendor/magento/magento2-base/dev/',
        'dev/tests/',
        'vendor/magento/magento-zf-db/.laminas-ci/mysql_permissions.sql',
        /* Magento 2.4.9+ uses php-db/phpdb (fork of laminas-db) with the same CI fixture */
        'vendor/php-db/phpdb/.laminas-ci/mysql_permissions.sql'
    ];

    /**
     * @param DirectoryList $directoryList
     * @param File $file
     * @param Json $json
     * @param SecurityStatusCacheFactory $securityStatusCacheFactory
     * @param ExcludedPathChecker $excludedPathChecker
     * @param mixed $position
     */
    public function __construct(
        DirectoryList              $directoryList,
        File                       $file,
        Json                       $json,
        SecurityStatusCacheFactory $securityStatusCacheFactory,
        ExcludedPathChecker        $excludedPathChecker,
        $position = null
    ) {
        $this->directoryList = $directoryList;
        $this->file = $file;
        $this->json = $json;
        $this->securityStatusCacheFactory = $securityStatusCacheFactory;
        $this->excludedPathChecker = $excludedPathChecker;
        $this->position = $position;
        parent::__construct($securityStatusCacheFactory);
    }

    /**
     * Check if issue exist
     *
     * @return int
     */
    public function issueExists()
    {
        $this->loadCache();
        return $this->issueExists;
    }

    /**
     * Update cache
     *
     * @return CheckSQLInRootAndSubFolder
     * @throws Exception
     */
    public function updateCache()
    {
        $rootFolder = $this->directoryList->getRoot();
        /*        $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($rootFolder, \FilesystemIterator::SKIP_DOTS)
                );*/
        $directoryIterator = new \RecursiveDirectoryIterator(
            $rootFolder,
            \FilesystemIterator::SKIP_DOTS
        );

        $filterIterator = new \RecursiveCallbackFilterIterator($directoryIterator, [$this, 'filterCallback']);

        $iterator = new \RecursiveIteratorIterator(
            $filterIterator,
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        $sqlPathFiles = [];

        foreach ($iterator as $file) {
            $fileInfo = $this->file->getPathInfo($file->getPathName());
            if ($file->isFile() && isset($fileInfo['extension']) && $fileInfo['extension'] == 'sql') {
                if (!$this->excludedPathChecker->isExcluded($file->getPathname(), $this->exclude)) {
                    $sqlPathFiles[] = $file->getPathname();
                }
            }
        }

        $securityStatus = $this->securityStatusCacheFactory->create()->load($this->getCode(), 'code');
        $securityStatus
            ->setCode($this->getCode())
            ->setIssueExists(
                count($sqlPathFiles) ?
                    SecurityCheckerInterface::CRITICAL :
                    SecurityCheckerInterface::OK
            )
            ->setDetails($this->json->serialize($sqlPathFiles))
            ->save();

        $this->cacheLoaded = false;

        return $this;
    }

    /**
     * Filter
     *
     * @param mixed $current
     * @param mixed $key
     * @param mixed $iterator
     * @return bool
     */
    private function filterCallback($current, $key, $iterator): bool
    {
        if ($current->isLink()) {
            return false;
        }

        // Do not descend into excluded directories (e.g. pub/media/catalog/product/cache).
        // The walk starts at the Magento root and skips symlinks, so paths here are already real.
        if ($current->isDir()
            && $this->excludedPathChecker->isExcludedRealPath($current->getPathname(), $this->exclude)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Get name
     *
     * @return string
     */
    public function getName(): string
    {
        return (string)__('Exposed SQL dump files');
    }

    /**
     * Get code
     *
     * @return string
     */
    public function getCode(): string
    {
        return 'CheckSQLInRootAndSubFolder';
    }

    /**
     * Get type
     *
     * @return int
     */
    public function getType(): int
    {
        return (int)$this->issueExists();
    }

    /**
     * Get position
     *
     * @return int
     */
    public function getPosition(): int
    {
        return (int)$this->position;
    }

    /**
     * Get details
     *
     * @return array
     */
    public function getDetails(): array
    {
        if (!is_array($this->details)) {
            $this->details = $this->json->unserialize($this->details);
        }

        return $this->details;
    }

    /**
     * Get suggestions
     *
     * @return string
     */
    public function getSuggestions(): string
    {
        return $this->issueExists != SecurityCheckerInterface::OK
            ? (string)__('Prevent database leaks by ensuring SQL backups are not publicly accessible. ' .
                ' Remove SQL files from public directories.')
            : $this->getResolvedMessage();
    }
}
