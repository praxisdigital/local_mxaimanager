@local @local_mxaimanager @javascript
Feature: Configure an Azure Voice Live provider
  As an administrator
  I can configure live conversation with a saved API key

  Scenario: Add an Azure Voice Live provider
    Given I log in as "admin"
    And I visit "/local/mxaimanager/view.php?view=manage_providers&action=add"
    When I set the field "Type" to "Azure Voice Live"
    And I set the field "Name" to "Azure live test"
    And I set the field "Azure resource endpoint" to "https://example.services.ai.azure.com"
    And I set the field "Azure API key" to "synthetic-azure-test-key"
    And I set the field "Live conversation model" to "gpt-realtime"
    And I set the field "Live conversation voice" to "da-DK-JeppeNeural"
    And I set the field "Transcription model" to "mai-transcribe-2"
    And I press "Save changes"
    Then I should see "Azure live test"
    And I should see "Azure Voice Live"
    And I should see "Live conversation"
    When I click on "//tr[.//*[contains(text(), 'Azure live test')]]//a[contains(@href, 'action=edit')]" "xpath_element"
    Then the field "Live conversation model" matches value "gpt-realtime"
    And the field "Live conversation voice" matches value "da-DK-JeppeNeural"
    And the field "Transcription model" matches value "mai-transcribe-2"

  Scenario: Require an Azure API key
    Given I log in as "admin"
    And I visit "/local/mxaimanager/view.php?view=manage_providers&action=add"
    When I set the field "Type" to "Azure Voice Live"
    And I set the field "Name" to "Azure live test"
    And I set the field "Azure resource endpoint" to "https://example.services.ai.azure.com"
    And I press "Save changes"
    Then I should see "Required"
    And the field "Azure API key" matches value ""

  Scenario: View and replace a saved Azure API key
    Given I log in as "admin"
    And I visit "/local/mxaimanager/view.php?view=manage_providers&action=add"
    When I set the field "Type" to "Azure Voice Live"
    And I set the field "Name" to "Azure regional test"
    And I set the field "Azure resource endpoint" to "https://swedencentral.api.cognitive.microsoft.com/"
    And I set the field "Azure API key" to "synthetic-azure-test-key"
    And I press "Save changes"
    Then I should see "Azure regional test"
    And I should not see "synthetic-azure-test-key"
    When I click on "//tr[.//*[contains(text(), 'Azure regional test')]]//a[contains(@href, 'action=edit')]" "xpath_element"
    Then the field "Azure API key" matches value "synthetic-azure-test-key"
    And "//input[@type='text' and @value='synthetic-azure-test-key']" "xpath_element" should exist
    When I set the field "Azure API key" to "synthetic-azure-replacement-key"
    And I press "Save changes"
    Then I should see "Azure regional test"
    And I should not see "synthetic-azure-replacement-key"
    When I click on "//tr[.//*[contains(text(), 'Azure regional test')]]//a[contains(@href, 'action=edit')]" "xpath_element"
    Then the field "Azure API key" matches value "synthetic-azure-replacement-key"

  Scenario: Override transcription for an Azure Voice Live feature
    Given an Azure Voice Live provider and live conversation feature exist
    And I log in as "admin"
    And I visit "/local/mxaimanager/view.php?view=manage_features&action=browse"
    When I click on "//tr[td[normalize-space(.)='Live conversation']]//a[contains(@href, 'action=edit')]" "xpath_element"
    Then I should not see "Transcription model"
    When I set the field "Provider Instance" to "Azure live feature provider"
    Then the field "Transcription model" matches value "Use provider default"
    When I set the field "Live conversation model" to "gpt-realtime"
    And I set the field "Transcription model" to "Recommended for the conversation model"
    And I press "Save changes"
    And I click on "//tr[td[normalize-space(.)='Live conversation']]//a[contains(@href, 'action=edit')]" "xpath_element"
    Then the field "Live conversation model" matches value "gpt-realtime"
    And the field "Transcription model" matches value "Recommended for the conversation model"
