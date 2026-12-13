@tool @tool_dataflows
Feature: Only site administrators can use dataflows
  Authoring a dataflow is equivalent to site administration, so every page needs
  moodle/site:config as well as the plugin's own capability.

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
    And the following "users" exist:
      | username |
      | manager1 |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | manager1 | manager | System       |           |

  Scenario: A manager cannot open any dataflows page
    Given I log in as "manager1"
    Then every dataflows page for "Flow A" should refuse access

  Scenario: Giving managers the dataflows capability does not let them in
    Given the following "permission overrides" exist:
      | capability                     | permission | role    | contextlevel | reference |
      | tool/dataflows:managedataflows | Allow      | manager | System       |           |
    And I log in as "manager1"
    Then every dataflows page for "Flow A" should refuse access

  Scenario: Site configuration alone, without the dataflows capability, does not let them in
    Given the following "permission overrides" exist:
      | capability         | permission | role    | contextlevel | reference |
      | moodle/site:config | Allow      | manager | System       |           |
    And I log in as "manager1"
    Then every dataflows page for "Flow A" should refuse access

  Scenario: A site administrator can open the dataflows pages
    Given I log in as "admin"
    When I open the "index" dataflows page for "Flow A"
    Then I should see "Flow A"
    When I open the "import" dataflows page for "Flow A"
    Then I should see "Dataflow file"
    When I open the "view" dataflows page for "Flow A"
    Then I should see "Reader"
    When I open the "edit" dataflows page for "Flow A"
    Then the field "Name" matches value "Flow A"
    When I open the "runs" dataflows page for "Flow A"
    Then I should see "Flow A"
    When I open the "view run" dataflows page for "Flow A"
    Then I should see "Flow A"
    When I open the "step chooser" dataflows page for "Flow A"
    Then I should see "Flow A"
    When I open the "step" dataflows page for "Flow A"
    Then the field "Name" matches value "Reader"
    When I open the "new step" dataflows page for "Flow A"
    Then I should see "Flow A"
    When I open the "run" dataflows page for "Flow A"
    Then I should see "Are you sure you want to run the dataflow 'Flow A' now?"
