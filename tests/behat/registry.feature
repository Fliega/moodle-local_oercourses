@local @local_oercourses
# Author: Fliega (http://fliega.com)
Feature: Manage the OER source registry
  In order to control which open educational resources teachers can build courses from
  As an administrator
  I need to add, check, approve, disable and delete upstream repositories

  Background:
    Given the following "local_oercourses > sources" exist:
      | name                     | repourl                                   | branch | licensespdx  |
      | Grundlagen der Statistik | https://github.com/example-uni/statistik  | main   | CC-BY-NC-4.0 |
      | Advanced Networking      | https://github.com/example-uni/networking | main   | CC-BY-ND-4.0 |
      | Physik im Alltag         | https://github.com/example-uni/physik     | main   | NOASSERTION  |

  Scenario: The registry lists the curated catalogue and the licence status of each source
    Given I log in as "admin"
    When I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    Then I should see "Dive into Deep Learning"
    And I should see "Needs review" in the "Grundlagen der Statistik" "table_row"
    And I should see "Blocked" in the "Advanced Networking" "table_row"
    And I should see "Approved" in the "Dive into Deep Learning" "table_row"

  Scenario: Add a source and see validation messages
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    When I follow "Or enter the details without scanning"
    And I set the following fields to these values:
      | Name       | Lineare Algebra          |
      | Repository | https://gitlab.com/x/y   |
      | Branch     | main                     |
    And I press "Save changes"
    Then I should see "Enter a GitHub repository URL"
    And I should see "Confirm that the repository may be reused before adding it."
    And I set the field "Repository" to "https://github.com/example-uni/lineare-algebra"
    And I set the field "Licence responsibility" to "1"
    And I press "Save changes"
    And I should see "The source \"Lineare Algebra\" was added."
    And I should see "Not checked yet" in the "Lineare Algebra" "table_row"

  Scenario: Approve a NonCommercial licence, disable and delete a source
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    When I press "Approve licence after review" action in the "Grundlagen der Statistik" report row
    Then I should see "The licence of \"Grundlagen der Statistik\" is approved."
    And I press "Disable" action in the "Grundlagen der Statistik" report row
    And I should see "The source \"Grundlagen der Statistik\" is disabled."
    And I press "Delete" action in the "Advanced Networking" report row
    And I press "Continue"
    And I should see "The source \"Advanced Networking\" was deleted."
    And "Advanced Networking" "table_row" should not exist

  Scenario: A source without a recognised licence cannot be approved
    Given I log in as "admin"
    When I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    Then I should see "Needs review" in the "Physik im Alltag" "table_row"
    And I should see "A source without a recognised licence cannot be approved."
    And "Approve licence after review" "link" should exist in the "Grundlagen der Statistik" "table_row"
    And "Approve licence after review" "link" should not exist in the "Physik im Alltag" "table_row"

  Scenario: Change the governance policy and read a source's audit log
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    And the field "Allow teachers to add custom repositories" matches value "0"
    When I set the field "Allow teachers to add custom repositories" to "1"
    And I press "Save policy"
    Then I should see "The governance policy was saved."
    And the field "Allow teachers to add custom repositories" matches value "1"
    And the "Block NoDerivatives licences" "checkbox" should be disabled
    And I press "Disable" action in the "Advanced Networking" report row
    And I press "Audit log" action in the "Advanced Networking" report row
    And I should see "Audit log: Advanced Networking"
    And I should see "Source disabled" in the "Admin User" "table_row"

  @javascript @accessibility
  Scenario: The registry pages meet accessibility standards
    Given I log in as "admin"
    When I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    Then the page should meet accessibility standards
    And I press "Audit log" action in the "Advanced Networking" report row
    And the page should meet accessibility standards
