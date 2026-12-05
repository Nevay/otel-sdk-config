<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition;

use Nevay\OTelSDK\Configuration\Internal\Config\Node\EnumNode;
use function in_array;

/**
 * @internal
 */
final class EnumNodeDefinition extends \Symfony\Component\Config\Definition\Builder\EnumNodeDefinition {
    use NodeDefinitionTrait;

    protected function instantiateNode(): EnumNode {
        $node = parent::instantiateNode();

        $values = $node->getValues();
        if ($this->default && !in_array($this->defaultValue, $values, true)) {
            $values[] = $this->defaultValue;
        }

        return new EnumNode($this->name, $this->parent, $values, $this->pathSeparator);
    }
}
