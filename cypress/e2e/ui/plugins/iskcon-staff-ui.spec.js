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
        cy.get('#sidebar-menu a[href$="/people/dashboard"]').should("have.length", 1).and("contain", "Today");
    });

    it("keeps each section's admin links", () => {
        cy.get('#sidebar-menu a[href$="/kiosk/admin"]').should("exist");
    });

    it("names the temple in the tab title instead of ChurchCRM", () => {
        cy.title().should("not.include", "ChurchCRM").and("include", " · ");
    });

    it("hides sidebar counters that read zero", () => {
        cy.get("#sidebar-menu .menu-counter").each(($counter) => {
            if ($counter.text().trim() === "0") {
                expect($counter.css("display"), $counter.attr("id")).to.eq("none");
            }
        });
    });

    it("fits the phone header on one row", () => {
        cy.viewport(390, 844);
        cy.visit("/groups/dashboard");
        cy.get("#topbarLanguage").should("not.be.visible");
        cy.get("#topbarSupport").should("not.be.visible");
        cy.get("#topbar").invoke("outerHeight").should("be.lessThan", 72);
    });

    it("replaces the floating add buttons with header and menu actions", () => {
        cy.get("#fab-container").should("not.be.visible");
        cy.get('#sidebar-menu a[href$="/PersonEditor.php"]').should("exist");
    });

    it("shows the temple mark beside the temple name instead of the ChurchCRM symbol", () => {
        cy.get("#sidebar .navbar-brand .crm-brand-logo-light")
            .should("have.attr", "src")
            .and("include", `/plugins/core/${PLUGIN_ID}/assets/temple-mark-ink.svg`);
        cy.get("#sidebar .navbar-brand .crm-brand-logo-dark")
            .should("have.attr", "src")
            .and("include", `/plugins/core/${PLUGIN_ID}/assets/temple-mark-paper.svg`);
        cy.get("#sidebar .navbar-brand-text").should("exist");
        cy.get('#sidebar .navbar-brand img[src*="churchcrm-symbol"]').should("not.exist");
    });

    it("shows the temple mark on the sign-in page", () => {
        cy.clearCookies();
        cy.visit("/session/begin");
        cy.get(".login-header-logo img.crm-temple-mark")
            .should("have.attr", "src")
            .and("include", `/plugins/core/${PLUGIN_ID}/assets/temple-mark-ink.svg`);
        cy.get(".login-header-church-name").should("exist");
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
