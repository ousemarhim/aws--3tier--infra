# ---------- RDS MySQL Multi-AZ ----------
resource "aws_db_subnet_group" "main" {
  name       = "${var.project}-db-subnets"
  subnet_ids = aws_subnet.data[*].id
}

resource "aws_db_instance" "main" {
  identifier              = "${var.project}-mysql"
  engine                  = "mysql"
  engine_version          = "8.0"
  instance_class          = var.db_instance_class
  allocated_storage       = 20
  storage_type            = "gp3"
  storage_encrypted       = true
  db_name                 = var.db_name
  username                = var.db_username
  password                = var.db_password
  multi_az                = true
  publicly_accessible     = false
  db_subnet_group_name    = aws_db_subnet_group.main.name
  vpc_security_group_ids  = [aws_security_group.rds.id]
  backup_retention_period = var.db_backup_retention
  skip_final_snapshot     = true # TP : evite de garder un snapshot payant
  deletion_protection     = false
}

# ---------- ElastiCache Redis (primary + replica) ----------
resource "aws_elasticache_subnet_group" "main" {
  name       = "${var.project}-cache-subnets"
  subnet_ids = aws_subnet.data[*].id
}

resource "aws_elasticache_replication_group" "redis" {
  replication_group_id       = "${var.project}-redis"
  description                = "Cache sessions et catalogue de cours"
  engine                     = "redis"
  node_type                  = var.cache_node_type
  port                       = 6379
  num_cache_clusters         = 2
  automatic_failover_enabled = true
  multi_az_enabled           = true
  subnet_group_name          = aws_elasticache_subnet_group.main.name
  security_group_ids         = [aws_security_group.redis.id]
}

# ---------- EFS (supports de cours partages) ----------
resource "aws_efs_file_system" "materials" {
  creation_token = "${var.project}-efs"
  encrypted      = true
  tags           = { Name = "${var.project}-materials" }
}

resource "aws_efs_mount_target" "materials" {
  count           = 2
  file_system_id  = aws_efs_file_system.materials.id
  subnet_id       = aws_subnet.data[count.index].id
  security_groups = [aws_security_group.efs.id]
}
