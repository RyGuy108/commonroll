/// <reference types="cypress" />

const PLUGIN_ID = "iskcon-staff-ui";

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

describe("ISKCON staff UI plugin", () => {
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

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit("/groups/dashboard");
    });

    it("loads the temple stylesheet", () => {
        cy.get(`link[rel=stylesheet][href*="/plugins/core/${PLUGIN_ID}/assets/staff-ui.css"]`).should("exist");
    });

    it("lists each section's dashboard by name instead of one link per group or class", () => {
        cy.get('#sidebar-menu a[href*="/groups/view/"]').should("not.exist");
        cy.get('#sidebar-menu a[href*="/groups/sundayschool/class/"]').should("not.exist");
        cy.get('#sidebar-menu a[href$="/groups/dashboard"]').should("contain", "Groups dashboard");
        cy.get('#sidebar-menu a[href$="/people/dashboard"]').should("contain", "People dashboard");
    });

    it("keeps each section's admin links", () => {
        cy.get('#sidebar-menu a[href$="/kiosk/admin"]').should("exist");
    });

    it("names the temple in the tab title instead of ChurchCRM", () => {
        cy.title().should("not.include", "ChurchCRM").and("include", " · ");
    });

    it("replaces the floating add buttons with header and menu actions", () => {
        cy.get("#fab-container").should("not.be.visible");
        cy.get('#sidebar-menu a[href$="/PersonEditor.php"]').should("exist");
    });
});

describe("Stock ChurchCRM menu without the plugin", () => {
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

    it("lists groups individually again", () => {
        cy.setupAdminSession();
        cy.visit("/groups/dashboard");
        cy.get('#sidebar-menu a[href*="/groups/view/"]').should("exist");
        cy.get('link[href*="staff-ui.css"]').should("not.exist");
        cy.title().should("include", "ChurchCRM:");
    });
});

describe("Sign-in page with the plugin", () => {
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

    it("leaves out the ChurchCRM social links", () => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get("input[name='User']").should("be.visible");
        cy.get(".auth-footer-social").should("not.exist");
    });
});
