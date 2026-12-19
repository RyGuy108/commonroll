/// <reference types="cypress" />

const PLUGIN_ID = "iskcon-staff-ui";

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

describe("Today panel with the ISKCON staff UI plugin", () => {
    let wasActive;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(true);
    });

    after(() => {
        setPluginActive(wasActive);
    });

    it("opens the People dashboard on today's actions, attention list and programs", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get("#todayPanel").should("be.visible").and("contain", "Today");
        cy.get("#todayActions a").should("have.length", 4).first().should("have.attr", "href").and("match", /\/PersonEditor\.php$/);
        cy.get("#todayAttention").should("be.visible");
        cy.get("#todayPrograms").should("be.visible");
        cy.get("#todayEventsCard").should("not.be.visible");
    });

    it("leaves out actions a volunteer cannot take", () => {
        cy.setupPersonaSession("zero-permission-staff");
        cy.visit("/people/dashboard");
        cy.get("#todayPanel").should("exist");
        cy.get("#todayActions").should("not.exist");
    });
});

describe("People dashboard without the plugin", () => {
    let wasActive;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(false);
    });

    after(() => {
        setPluginActive(wasActive);
    });

    it("has no Today panel", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get("#todayEventsCard").should("exist");
        cy.get("#todayPanel").should("not.exist");
    });
});
