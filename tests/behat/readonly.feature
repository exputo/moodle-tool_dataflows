@tool @tool_dataflows
Feature: Read-only mode stops changes to dataflows
  With the readonly setting on, no page may change a dataflow, even when the
  request is made directly rather than from the plugin's own links.

  Background:
    Given the following "tool_dataflows > dataflows" exist:
      | name   | enabled |
      | Flow A | 1       |
    And the following "tool_dataflows > steps" exist:
      | dataflow | name   | type                |
      | Flow A   | Reader | connector_debugging |
    And the following "tool_dataflows > runs" exist:
      | dataflow |
      | Flow A   |
    And the following config values are set as admin:
      | config   | value | plugin         |
      | readonly | 1     | tool_dataflows |
    And I log in as "admin"

  Scenario: The dataflow form does not save
    Given I open the "edit" dataflows page for "Flow A"
    When I set the field "Name" to "Changed flow"
    And I press "Save changes"
    Then I should see "\"Read Only\" is currently active"
    And the dataflow "Flow A" should be enabled with 1 step

  Scenario: The step form does not save
    Given I open the "step" dataflows page for "Flow A"
    When I set the field "Name" to "Changed step"
    And I press "Save changes"
    Then I should see "\"Read Only\" is currently active"
    And I open the "view" dataflows page for "Flow A"
    And I should see "Reader"
    And I should not see "Changed step"

  Scenario: Steps and dataflows cannot be removed or disabled
    When I open the "remove step" dataflows page for "Flow A"
    Then I should see "\"Read Only\" is currently active"
    And the dataflow "Flow A" should be enabled with 1 step
    When I open the "disable" dataflows page for "Flow A"
    Then I should see "\"Read Only\" is currently active"
    And the dataflow "Flow A" should be enabled with 1 step
    When I open the "remove" dataflows page for "Flow A"
    Then I should see "\"Read Only\" is currently active"
    And the dataflow "Flow A" should be enabled with 1 step
