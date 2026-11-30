<?php
namespace verbb\hyper\integrations;

use craft\base\McpOutputFieldInterface as CraftMcpOutputFieldInterface;

// Craft 5.12.1 added this interface, after Hyper's minimum Craft version. Declaring a class against a
// missing interface is fatal, so the Craft interface is only inherited where it exists.
if (interface_exists(CraftMcpOutputFieldInterface::class)) {
    /**
     * Lets Hyper fields return their links to Craft's MCP tools (Craft 5.12.1+).
     */
    interface McpOutputFieldInterface extends CraftMcpOutputFieldInterface
    {
    }
} else {
    /**
     * Stands in for Craft's MCP output interface on Craft versions before 5.12.1.
     */
    interface McpOutputFieldInterface
    {
    }
}
