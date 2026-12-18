"""Error type retained for callers of the optional Worktrunk compatibility entry."""


class Hold(Exception):
    pass


def require(condition, message):
    if not condition:
        raise Hold(message)
