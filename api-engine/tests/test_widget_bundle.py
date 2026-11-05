"""The widget is served as one script, its helpers joined ahead of it."""
import main


async def test_the_welcome_rules_come_before_the_widget():
    body = (await main.get_widget_script()).body.decode("utf-8")
    assert "__ChatbotWelcome" in body
    assert body.index("__ChatbotWelcome") < body.index("cb_session_")


async def test_the_welcome_rules_are_served_alone_too():
    response = await main.get_welcome_script()
    assert response.path.endswith("welcome.js")
