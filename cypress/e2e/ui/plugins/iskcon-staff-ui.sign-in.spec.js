/// <reference types="cypress" />

import { contrastRatio, effectiveBackground } from "../../../support/colour";

const PLUGIN_ID = "iskcon-staff-ui";
const MAROON = "rgb(123, 30, 43)";
const VIEWPORTS = [
    [390, 844],
    [768, 1024],
    [1440, 900],
];
// cypress-axe's default path to axe-core resolves outside the repo in CI, so name it from the project root.
const AXE = { axeCorePath: "node_modules/axe-core/axe.min.js" };
const WCAG_AA = { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] } };

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

// Collect each violation's rule and elements so a failure names them in the CI report.
const checkA11yNamed = (context) => {
    const found = [];
    cy.checkA11y(
        context,
        WCAG_AA,
        (violations) => {
            violations.forEach((v) => {
                found.push(`${v.id} (${v.impact}): ${v.nodes.map((n) => n.target.join(" ")).join(", ")}`);
            });
        },
        true,
    );
    cy.then(() => {
        if (found.length > 0) {
            throw new Error(`axe WCAG 2.2 AA violations: ${found.join(" | ")}`);
        }
    });
};

const checkPage = (path, ready) => {
    VIEWPORTS.forEach(([width, height]) => {
        cy.viewport(width, height);
        cy.visit(path);
        cy.get(ready).should("be.visible");
        cy.injectAxe(AXE);
        checkA11yNamed(null);
    });
};

describe("ISKCON staff UI: sign-in pages", () => {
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

    describe("signed out", () => {
        beforeEach(() => {
            cy.clearCookies();
        });

        it("draws the sign-in page on the plain temple page with a solid maroon button", () => {
            cy.visit("/session/begin");
            cy.get(`link[rel=stylesheet][href*="/plugins/core/${PLUGIN_ID}/assets/staff-ui.css"]`).should("exist");
            cy.get("body").then(($body) => {
                const before = window.getComputedStyle($body[0], "::before").content;
                expect(before === "none" || before === "normal", "no photo overlay").to.eq(true);
            });
            cy.get(".btn-sign-in")
                .should("have.css", "background-image", "none")
                .and("have.css", "background-color", MAROON);
            cy.get(".auth-footer-social").should("not.be.visible");
        });

        it("gives the form fields a 3:1 outline", () => {
            cy.visit("/session/begin");
            cy.get("#UserBox, #PasswordBox").each(($input) => {
                const style = window.getComputedStyle($input[0]);
                const ratio = contrastRatio(style.borderTopColor, effectiveBackground($input[0].parentElement));
                expect(ratio, `${$input.attr("id")} border`).to.be.at.least(3);
            });
        });

        it("passes axe WCAG 2.2 AA on the sign-in page at 390, 768 and 1440 px", () => {
            checkPage("/session/begin", "#UserBox");
        });

        it("passes axe WCAG 2.2 AA on the password reset request at 390, 768 and 1440 px", () => {
            checkPage("/session/forgot-password/reset-request", "input[name='username']");
        });
    });

    describe("two-factor step", () => {
        beforeEach(() => cy.setupStandardSession());

        it("passes axe WCAG 2.2 AA on the authenticator code page at 390, 768 and 1440 px", () => {
            checkPage("/session/two-factor", "#TwoFACode");
        });

        it("passes axe WCAG 2.2 AA on the recovery code page at 390, 768 and 1440 px", () => {
            checkPage("/session/two-factor?recovery", "#TwoFACode");
        });
    });
});
