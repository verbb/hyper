<?php
namespace verbb\hyper\integrations;

use craft\base\InputSchemaFieldInterface as CraftInputSchemaFieldInterface;

// Craft 5.12 added this interface, after Hyper's minimum Craft version. Declaring a class against a
// missing interface is fatal, so the Craft interface is only inherited where it exists.
if (interface_exists(CraftInputSchemaFieldInterface::class)) {
    /**
     * Lets Hyper fields describe the links Craft's MCP tools can write (Craft 5.12+).
     */
    interface McpInputSchemaFieldInterface extends CraftInputSchemaFieldInterface
    {
    }
} else {
    /**
     * Stands in for Craft's input schema interface on Craft versions before 5.12.
     */
    interface McpInputSchemaFieldInterface
    {
    }
}
