..  _important-container-children-without-xclass-1796055433:

==============================================================
Important: Container children are translated without an XCLASS
==============================================================


Description
===========

With b13/container installed, the DataHandler command `deepltranslate` is
passed on to the children of a container element, as b13/container itself
does for `localize`. Up to now deepltranslate-core did this by replacing
:php:`\B13\Container\Hooks\Datahandler\CommandMapPostProcessingHook` with an
XCLASS. Only one XCLASS of a class can be active, so no other extension could
do the same for a command of its own, and the XCLASS depended on internal
methods of b13/container.

The command is now passed on by a DataHandler hook of its own,
:php-short:`\WebVision\Deepltranslate\Core\Hooks\ContainerChildrenTranslateHook`,
registered only when EXT:container is loaded. Children of nested containers
are translated as well, as before.

Impact
======

The class `WebVision\Deepltranslate\Core\Override\CommandMapPostProcessingHook`
has been removed, and the hook of b13/container is no longer replaced.
Translations of container elements and their children are unchanged.

An installation that extended the removed class, or that registered a hook
of its own to work around the XCLASS, can drop that code.
