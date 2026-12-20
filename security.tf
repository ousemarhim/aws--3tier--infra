# ---------- Chainage de Security Groups ----------
resource "aws_security_group" "alb" {
  name        = "${var.project}-sg-alb"
  description = "ALB : HTTP/HTTPS depuis Internet"
  vpc_id      = aws_vpc.main.id

  ingress {
    description = "HTTP"
    from_port   = 80
    to_port     = 80
    protocol    = "tcp"
    cidr_blocks = ["0.0.0.0/0"]
  }

  ingress {
    description = "HTTPS"
    from_port   = 443
    to_port     = 443
    protocol    = "tcp"
    cidr_blocks = ["0.0.0.0/0"]
  }

  egress {
    from_port   = 0
    to_port     = 0
    protocol    = "-1"
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = { Name = "${var.project}-sg-alb" }
}

resource "aws_security_group" "app" {
  name        = "${var.project}-sg-app"
  description = "EC2 : HTTP depuis ALB uniquement"
  vpc_id      = aws_vpc.main.id

  ingress {
    description     = "HTTP depuis ALB"
    from_port       = 80
    to_port         = 80
    protocol        = "tcp"
    security_groups = [aws_security_group.alb.id]
  }

  egress {
    from_port   = 0
    to_port     = 0
    protocol    = "-1"
    cidr_blocks = ["0.0.0.0/0"]
  }

  tags = { Name = "${var.project}-sg-app" }
}

resource "aws_security_group" "rds" {
  name        = "${var.project}-sg-rds"
  description = "MySQL depuis sg-app uniquement"
  vpc_id      = aws_vpc.main.id

  ingress {
    from_port       = 3306
    to_port         = 3306
    protocol        = "tcp"
    security_groups = [aws_security_group.app.id]
  }

  tags = { Name = "${var.project}-sg-rds" }
}

resource "aws_security_group" "redis" {
  name        = "${var.project}-sg-redis"
  description = "Redis depuis sg-app uniquement"
  vpc_id      = aws_vpc.main.id

  ingress {
    from_port       = 6379
    to_port         = 6379
    protocol        = "tcp"
    security_groups = [aws_security_group.app.id]
  }

  tags = { Name = "${var.project}-sg-redis" }
}

resource "aws_security_group" "efs" {
  name        = "${var.project}-sg-efs"
  description = "NFS depuis sg-app uniquement"
  vpc_id      = aws_vpc.main.id

  ingress {
    from_port       = 2049
    to_port         = 2049
    protocol        = "tcp"
    security_groups = [aws_security_group.app.id]
  }

  tags = { Name = "${var.project}-sg-efs" }
}
