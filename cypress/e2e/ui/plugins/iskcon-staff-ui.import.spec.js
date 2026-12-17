/// <reference types="cypress" />

// Slice 7: contact import with per-person consent and a review step before saving.

const PLUGIN_ID = "iskcon-staff-ui";
const AXE = { axeCorePath: "node_modules/axe-core/axe.min.js" };
const WCAG_AA = { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] } };
const CONSENT = ["Email OK", "Text OK", "Photo OK"];
const WIDTHS = [1440, 768, 390];

// Check one card at every target width, then return to the desktop width.
const checkCardAtWidths = (context) => {
    cy.injectAxe(AXE);
    WIDTHS.forEach((width) => {
        cy.viewport(width, 900);
        checkA11yNamed(context, width);
    });
    cy.viewport(1440, 900);
};

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

const checkA11yNamed = (context, width) => {
    const found = [];
    cy.checkA11y(
        context,
        WCAG_AA,
        (violations) => {
            violations.forEach((v) => {
                const nodes = v.nodes.map((n) => {
                    const d = v.id === "color-contrast" ? n.any[0]?.data : null;
                    const colours = d ? ` [${d.fgColor} on ${d.bgColor}, ${d.contrastRatio}]` : "";
                    return n.target.join(" ") + colours;
                });
                found.push(`${v.id} (${v.impact}) at ${width}px: ${nodes.join(", ")}`);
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

describe("ISKCON staff UI: contact import", () => {
    let wasActive;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(true);
    });

    after(() => {
        // Remove the imported people and their families so the test database keeps its row counts.
        const personIds = [];
        cy.makePrivateAdminAPICall("GET", "/api/persons/search/ConsentTest", null, 200).then((resp) => {
            (resp.body || []).forEach((hit) => {
                if (hit.objid) personIds.push(hit.objid);
            });
        });
        cy.then(() => {
            const familyIds = [];
            personIds.forEach((personId) => {
                cy.makePrivateAdminAPICall("GET", `/api/person/${personId}`, null, [200, 404]).then((resp) => {
                    const familyId = Number(resp.body?.FamId || 0);
                    if (familyId > 0 && !familyIds.includes(familyId)) familyIds.push(familyId);
                });
            });
            cy.then(() => {
                cy.cleanupFamilies(familyIds);
                cy.cleanupPeople(personIds);
            });
        });
        setPluginActive(wasActive);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("maps consent columns, shows a review before saving, and records consent per person", () => {
        cy.viewport(1440, 900);
        cy.visit("admin/import/csv");
        cy.get("#csvFile").selectFile("cypress/fixtures/test_import_consent.csv", { force: true });
        cy.get("#csv-import-form").submit();
        cy.get("#mapping-card").should("be.visible");

        CONSENT.forEach((name) => {
            cy.get(`#mapping-tbody select.mapping-select[data-header="${name}"]`).should(($sel) =>
                expect($sel.val()).to.match(/^pprop_\d+$/),
            );
        });

        checkCardAtWidths("#mapping-card");

        cy.get("#review-import").click();
        cy.get("#review-card").should("be.visible");
        cy.get("#mapping-card").should("not.be.visible");
        // Focus moves to the review card's title, not back to the page body.
        cy.focused().should("contain.text", "Review Import");
        cy.get("#review-people").should("have.text", "3");
        cy.get("#review-families").should("have.text", "2");
        cy.get("#review-skipped").should("have.text", "1");
        cy.get("#review-head").should("contain.text", "Email OK (2)").and("contain.text", "Photo OK (1)");
        cy.get("#review-tbody tr").should("have.length", 3).first().should("contain.text", "allThree");

        // Nothing is saved at the review step.
        cy.request("GET", "/api/search/ConsentTest").then((response) => {
            const persons = response.body.find((g) => g.text.startsWith("Persons"));
            expect(persons, "no ConsentTest person before Import Data").to.be.undefined;
        });

        checkCardAtWidths("#review-card");

        cy.get("#back-to-mapping").click();
        cy.get("#mapping-card").should("be.visible");
        cy.focused().should("contain.text", "Map Columns");
        cy.get("#review-card").should("not.be.visible");
        cy.get("#review-import").click();
        cy.get("#review-card").should("be.visible");

        cy.get("#execute-import").click();
        cy.get("#summary-card", { timeout: 20000 }).should("be.visible");
        cy.get("#summary-imported").should("have.text", "3");

        cy.request("GET", "/api/search/ConsentTest").then((response) => {
            const persons = response.body.find((g) => g.text.startsWith("Persons"));
            const idFor = {};
            persons.children.forEach((child) => {
                const match = child.uri.match(/\/people\/view\/(\d+)/);
                if (match) idFor[child.text.split(" ")[0]] = match[1];
            });

            const consentOf = (first) =>
                cy
                    .makePrivateAdminAPICall("GET", `/api/people/properties/person/${idFor[first]}`, null, 200)
                    .then((resp) => resp.body.map((p) => p.name).filter((n) => CONSENT.includes(n)).sort());

            consentOf("allThree").should("deep.equal", ["Email OK", "Photo OK", "Text OK"]);
            consentOf("emailOnly").should("deep.equal", ["Email OK"]);
            consentOf("noneGiven").should("deep.equal", []);
        });
    });
});
