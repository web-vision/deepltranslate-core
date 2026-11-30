<?php

declare(strict_types=1);

namespace WebVision\Deepltranslate\Core\Hooks;

use B13\Container\Domain\Factory\ContainerFactory;
use B13\Container\Domain\Factory\Exception as ContainerFactoryException;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * Passes the `deepltranslate` command of a b13/container element on to its children,
 * as b13/container itself does for `localize`. Nested containers are handled by the
 * same hook again when their own `deepltranslate` command is processed.
 *
 * Registered in ext_localconf.php only when EXT:container is loaded. Without it, the
 * factory is null and the hook does nothing.
 *
 * @internal not part of the public API, only meant to be registered as DataHandler hook.
 */
final class ContainerChildrenTranslateHook
{
    public function __construct(
        private readonly ?ContainerFactory $containerFactory,
    ) {}

    /**
     * @param int|string $id
     * @param mixed $value
     * @param mixed $pasteUpdate
     * @param mixed $pasteDatamap
     */
    public function processCmdmap_postProcess(
        string $command,
        string $table,
        $id,
        $value,
        DataHandler $dataHandler,
        $pasteUpdate,
        $pasteDatamap
    ): void {
        if ($this->containerFactory === null || $command !== 'deepltranslate' || $table !== 'tt_content') {
            return;
        }
        if (!MathUtility::canBeInterpretedAsInteger($id) || (int)$id <= 0) {
            return;
        }

        // buildContainer() is the container check: it throws for a record that is not a
        // container element (or cannot be loaded), so any other element ends here.
        // b13/container's own CommandMapPostProcessingHook detects containers the same way.
        try {
            $container = $this->containerFactory->buildContainer((int)$id);
        } catch (ContainerFactoryException) {
            return;
        }

        foreach ($container->getChildRecords() as $childRecord) {
            $childDataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $childDataHandler->enableLogging = $dataHandler->enableLogging;
            $childDataHandler->start(
                [],
                [
                    'tt_content' => [
                        (int)$childRecord['uid'] => [
                            'deepltranslate' => $value,
                        ],
                    ],
                ],
                $dataHandler->BE_USER
            );
            $childDataHandler->process_cmdmap();
        }
    }
}
