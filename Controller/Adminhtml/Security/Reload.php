<?php
/**
 * Copyright © Magefan (support@magefan.com). All rights reserved.
 * Please visit Magefan.com for license details (https://magefan.com/end-user-license-agreement).
 */

declare(strict_types=1);

namespace Magefan\Security\Controller\Adminhtml\Security;

use Magefan\Security\Api\SecurityCheckerUpdateCacheInterface;
use Magefan\Security\Api\SecurityCheckerPoolInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Result\PageFactory;
use Magento\Backend\App\Action\Context;
use Magefan\Security\Model\Config;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Shell;
use Magefan\Security\Console\Command\RefreshCommand;

class Reload extends \Magento\Backend\App\Action
{
    /**
     * @var SecurityCheckerUpdateCacheInterface
     */
    private $securityCheckerUpdateCache;

    /**
     * @var SecurityCheckerPoolInterface
     */
    private $securityCheckerPool;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var PageFactory
     */
    private $resultPageFactory;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Shell
     */
    private $shell;

    /**
     * @param SecurityCheckerUpdateCacheInterface $securityCheckerUpdateCache
     * @param SecurityCheckerPoolInterface $securityCheckerPool
     * @param CacheInterface $cache
     * @param Json $json
     * @param PageFactory $resultPageFactory
     * @param Config $config
     * @param Context $context
     * @param Shell $shell
     */
    public function __construct(
        SecurityCheckerUpdateCacheInterface $securityCheckerUpdateCache,
        SecurityCheckerPoolInterface        $securityCheckerPool,
        CacheInterface                      $cache,
        Json                                $json,
        PageFactory                         $resultPageFactory,
        Config                              $config,
        Context                             $context,
        Shell                               $shell
    ) {
        $this->securityCheckerUpdateCache = $securityCheckerUpdateCache;
        $this->securityCheckerPool = $securityCheckerPool;
        $this->cache = $cache;
        $this->json = $json;
        $this->resultPageFactory = $resultPageFactory;
        $this->config = $config;
        $this->shell = $shell;
        parent::__construct($context);
    }

    /**
     * Update security data
     */
    public function execute()
    {
        $isAjax = $this->getRequest()->isAjax();

        if (!$this->config->isEnabled()) {
            if ($isAjax) {
                $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
                $result->setData(['error' => (string)__('Magefan Security is disabled.')]);
                return $result;
            }
            $this->messageManager->addWarningMessage(
                __('Mage' . 'fan Sec' . 'ur' . 'i' . 'ty' . ' is dis' . 'abled. Plea' .
                    'se enable it in Stores> Configuration > Mag' . 'efan Extensions > Sec' . 'ur' . 'i' . 'ty.')
            );
        } else {
            $code  = $this->_request->getParam('code', null);
            $token = bin2hex(random_bytes(8));

            $total = $code ? 1 : count($this->securityCheckerPool->get());
            $this->cache->save(
                $this->json->serialize(['done' => 0, 'total' => $total]),
                'mfsecurity_progress_' . $token,
                [],
                3600
            );

            $this->dispatchBackgroundRefresh($code, $token);

            if ($isAjax) {
                $statusUrl = $this->getUrl('mfsecurity/security/status', [
                    'token' => $token,
                    '_nosid' => true
                ]);
                $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
                $result->setData(['token' => $token, 'total' => $total, 'status_url' => $statusUrl]);
                return $result;
            }

            $this->messageManager->addSuccessMessage(__('Security status refresh has been queued.'));
        }

        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setUrl($this->_redirect->getRefererUrl());
        return $resultRedirect;
    }

    /**
     * Run the security refresh via the Magento CLI using Shell.
     *
     * @param string|null $code
     * @param string|null $token
     * @return void
     */
    private function dispatchBackgroundRefresh($code, $token)
    {
        $phpBin = PHP_BINARY;
        // From a web request PHP_BINARY is the SAPI binary (php-fpm, LiteSpeed lsphp, php-cgi) or empty (mod_php),
        // none of which can run bin/magento, so use the CLI binary of the same PHP version instead
        if (empty($phpBin) || PHP_SAPI !== 'cli') {
            // With several PHP versions installed (Debian/Ubuntu: /usr/bin/php8.2, /usr/bin/php8.4, ...)
            // PHP_BINDIR/php points to the system default CLI, which may differ from the web PHP version
            // and fail on composer platform check, so prefer the versioned binary of the running PHP
            $versionedBin = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            // @ - is_executable() emits a warning when the binary is outside open_basedir
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- no framework alternative for executable check
            if (@is_executable($versionedBin)) {
                $phpBin = $versionedBin;
            } else {
                $phpBin = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
                // Under open_basedir (e.g. Plesk) the CLI binary usually cannot be checked from FPM,
                // but exec() can still run it, so keep the same-version binary instead of "php" from PATH.
                // phpcs:ignore Magento2.Functions.DiscouragedFunction -- no framework alternative for executable check
                if (!@is_executable($phpBin) && !ini_get('open_basedir')) {
                    $phpBin = 'php';
                }
            }
        }

        // File scans need more memory than the CLI default on many hosts (e.g. 128M on Plesk)
        $cmd  = '%s -d memory_limit=2G %s ' . RefreshCommand::COMMAND_NAME;
        $args = [$phpBin, BP . '/bin/magento'];

        if ($code) {
            $cmd    .= ' --code=%s';
            $args[] = $code;
        }
        if ($token) {
            $cmd    .= ' --token=%s';
            $args[] = $token;
        }

        try {
            $this->shell->execute($cmd . ' > /dev/null 2>&1 &', $args);
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage(
                __('Security status update failed: %1', $e->getMessage())
            );
        }
    }

    /**
     * Check if user has permissions to access this controller
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed("Magefan_Security::refresh");
    }
}
